<?php
namespace App\Services;

use App\Repositories\RevenueComparison;
use App\Config\Database;
use App\Repositories\CustomerRepository;
use App\Repositories\PredictionRepository;
use App\Repositories\ProductRepository;
use App\Repositories\SupplierRepository;

/// Answers a few common questions straight from the database when the AI
/// service is unavailable.
///
/// Three intents it can answer exactly; any other question gets the business
/// overview with a line saying it is a summary, so the user is never left
/// with an error message.
class LocalAnswerService {
    private const INTENT_DEBTS = 'debts';
    private const INTENT_STOCK = 'stock';
    private const INTENT_ACTIVITY = 'activity';

    /// Accent-free, lowercase keywords — the question is normalised the same way.
    private const KEYWORDS = [
        self::INTENT_DEBTS => [
            'owe', 'owes', 'owing', 'debt', 'debts', 'unpaid', 'receivable',
            'receivables', 'outstanding',
            'doit', 'doivent', 'dette', 'dettes', 'impaye', 'impayes', 'impayee',
            'impayees', 'creance', 'creances', 'solde', 'soldes',
        ],
        self::INTENT_STOCK => [
            'stock', 'stocks', 'restock', 'reorder', 'shortage', 'threshold', 'low',
            'running', 'run', 'runs', 'risk', 'risks', 'empty', 'inventory', 'order',
            'epuisement', 'risque', 'risquent', 'inventaire', 'manquer',
            'rupture', 'ruptures', 'seuil', 'seuils', 'reappro', 'manque',
            'epuise', 'epuises', 'commander',
        ],
        self::INTENT_ACTIVITY => [
            'sale', 'sales', 'revenue', 'turnover', 'sold', 'month', 'monthly',
            // The wording of the suggestion chips, which is what most users tap.
            'summary', 'activity', 'business', 'performance', 'overview',
            'vente', 'ventes', 'chiffre', 'affaires', 'mois', 'vendu', 'ca',
            'resume', 'activite', 'bilan', 'apercu', 'synthese',
        ],
    ];

    /// Returns a ready-to-display markdown answer.
    public function answer(string $tenantId, string $question, string $locale = 'en', string $role = 'admin'): string {
        $fr = $locale === 'fr';
        $this->role = $role;
        $intent = $this->detect($question);

        // Asked about something the role may not open: say so, give no figure.
        $needs = [
            self::INTENT_DEBTS => 'view_customers',
            self::INTENT_STOCK => 'view_products',
        ][$intent] ?? null;
        if ($needs !== null && !$this->can($needs)) {
            return $fr
                ? "Votre rôle n'a pas accès à ces informations."
                : 'Your role does not have access to this information.';
        }
        if (!$this->can('view_sales') && ($intent === self::INTENT_ACTIVITY || $intent === null)) {
            $intent = self::INTENT_STOCK;
            if (!$this->can('view_products')) {
                return $fr
                    ? "Votre rôle n'a pas accès à ces informations."
                    : 'Your role does not have access to this information.';
            }
        }
        if ($intent === null) {
            $lead = $fr
                ? "Je ne peux pas répondre précisément à cette question pour le moment. Voici un résumé de votre activité :"
                : "I can't answer that exact question right now. Here is a summary of your business:";
            return $lead . "

" . $this->activity($tenantId, $fr);
        }

                $body = match ($intent) {
            self::INTENT_DEBTS => $this->debts($tenantId, $fr),
            self::INTENT_STOCK => $this->stock($tenantId, $fr),
            self::INTENT_ACTIVITY => $this->activity($tenantId, $fr),
        };

        // The app marks these answers with a "Local data" pill, so the text
        // itself carries no disclaimer.
        return $body;
    }

    private string $role = 'admin';

    private function can(string $permission): bool {
        return \App\Core\Permissions::can($this->role, $permission);
    }

    private function detect(string $question): ?string {
        $text = $this->normalize($question);

        $best = null;
        $bestScore = 0;
        foreach (self::KEYWORDS as $intent => $words) {
            $score = 0;
            foreach ($words as $word) {
                if (str_contains($text, ' ' . $word . ' ')) $score++;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $intent;
            }
        }

        return $bestScore > 0 ? $best : null;
    }

    /// Lowercase, accents stripped, punctuation turned into spaces and padded,
    /// so "Qui me doit de l'argent ?" matches the keyword "doit".
    private function normalize(string $text): string {
        $text = mb_strtolower($text, 'UTF-8');
        $text = strtr($text, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e',
            'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u',
            'û' => 'u', 'ü' => 'u', 'ç' => 'c',
        ]);
        $text = preg_replace('/[^a-z0-9]+/', ' ', $text);
        return ' ' . trim($text) . ' ';
    }

    // ───────────────────────── Intents ─────────────────────────

    private function debts(string $tenantId, bool $fr): string {
        $customers = (new CustomerRepository())->findAllByTenant($tenantId);

        $owing = [];
        $total = 0.0;
        foreach ($customers as $c) {
            $balance = (float) $c['total_purchases'] - (float) $c['total_paid'];
            if ($balance <= 0.009) continue;

            $limit = (float) $c['credit_limit'];
            $owing[] = [
                'name' => $c['name'],
                'balance' => $balance,
                'over_limit' => $limit > 0 && $balance > $limit,
            ];
            $total += $balance;
        }

        if (!$owing) {
            return $fr
                ? "**Aucun client** ne vous doit d'argent actuellement."
                : '**No customer** owes you money right now.';
        }

        usort($owing, fn($a, $b) => $b['balance'] <=> $a['balance']);
        $count = count($owing);

        $lines = [];
        $lines[] = $fr
            ? ($count === 1
                ? "**1 client** vous doit **{$this->dt($total)}**."
                : "**$count clients** vous doivent au total **{$this->dt($total)}**.")
            : ($count === 1
                ? "**1 customer** owes you **{$this->dt($total)}**."
                : "**$count customers** owe you a total of **{$this->dt($total)}**.");
        $lines[] = '';

        foreach ($owing as $o) {
            $line = '- **' . $o['name'] . '** — ' . $this->dt($o['balance']);
            if ($o['over_limit']) {
                $line .= $fr ? ' · plafond de crédit dépassé' : ' · over credit limit';
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    private function stock(string $tenantId, bool $fr): string {
        $products = (new ProductRepository())->findAllByTenant($tenantId);

        // Coverage and the quantity to order, so the answer can be acted on.
        $forecast = array_column(
            (new PredictionRepository())->stockForecast($tenantId), null, 'product_id'
        );

        $out = [];
        $low = [];
        $soon = [];
        foreach ($products as $p) {
            if (!(int) $p['is_active']) continue;

            $stock = (int) $p['current_stock'];
            $min = (int) $p['min_threshold'];
            $entry = [
                'name' => $p['name'],
                'stock' => $stock,
                'unit' => $p['unit'] ?? '',
                'min' => $min,
                'next' => $this->nextStep($forecast[$p['id']] ?? null, $p['unit'] ?? '', $fr),
            ];

            if ($stock <= 0) {
                $out[] = $entry;
            } elseif ($stock <= $min) {
                $low[] = $entry;
            } elseif (($forecast[$p['id']]['urgency'] ?? '') === 'warning') {
                $soon[] = $entry;
            }
        }

        if (!$out && !$low && !$soon) {
            return $fr
                ? "**Aucun produit** n'est en rupture ni sous son seuil."
                : '**No product** is out of stock or below its threshold.';
        }

        $lines = [];

        if ($out) {
            $lines[] = $fr
                ? '**Rupture de stock (' . count($out) . ')**'
                : '**Out of stock (' . count($out) . ')**';
            foreach ($out as $p) {
                $lines[] = '- **' . $p['name'] . '** — 0 ' . $p['unit']
                    . ($fr ? ' · seuil ' : ' · threshold ') . $p['min'] . $p['next'];
            }
            $lines[] = '';
        }

        if ($low) {
            $lines[] = $fr
                ? '**Stock bas (' . count($low) . ')**'
                : '**Low stock (' . count($low) . ')**';
            foreach ($low as $p) {
                $lines[] = '- **' . $p['name'] . '** — ' . $p['stock'] . ' ' . $p['unit']
                    . ($fr ? ' · seuil ' : ' · threshold ') . $p['min'] . $p['next'];
            }
            $lines[] = '';
        }

        if ($soon) {
            $lines[] = $fr
                ? '**À réapprovisionner bientôt (' . count($soon) . ')**'
                : '**Reorder soon (' . count($soon) . ')**';
            foreach ($soon as $p) {
                $lines[] = '- **' . $p['name'] . '** — ' . $p['stock'] . ' ' . $p['unit']
                    . ($fr ? ' · seuil ' : ' · threshold ') . $p['min'] . $p['next'];
            }
        }

        return trim(implode("\n", $lines));
    }

    /// " · 4 days of coverage · order 58" for one product of the forecast.
    private function nextStep(?array $f, string $unit, bool $fr): string {
        if (!$f) return '';
        $days = $f['days_of_coverage'];
        if ($days === null) {
            return $fr ? ' · aucune vente sur 30 jours' : ' · no sales in the last 30 days';
        }
        $days = (int) max(0, $days);
        $text = ' · ' . $days . ($fr
            ? ($days > 1 ? ' jours' : ' jour') . ' de couverture'
            : ($days === 1 ? ' day' : ' days') . ' of coverage');
        if ($f['suggested_order'] > 0) {
            $text .= ' · **' . ($fr ? 'à commander : ' : 'order ')
                . $f['suggested_order'] . ($unit === '' ? '' : ' ' . $unit) . '**';
        }
        return $text;
    }

    /// Sales over the last 30 days, then the cash position and the stock — the same
    /// six figures the dashboard shows.
    private function activity(string $tenantId, bool $fr): string {
        $pdo = Database::connect();

        // ── Last 30 days against the 30 days before (as on Home and in the report) ──
        $rev = RevenueComparison::compute($pdo, $tenantId);
        $currentTotal = $rev['revenue'];
        $currentCount = $rev['count'];
        $previousTotal = $rev['previous_revenue'];
        $previousCount = $rev['previous_count'];

        // ── Money owed, both ways ──
        $receivables = 0.0;
        $owingCustomers = 0;
        foreach ((new CustomerRepository())->findAllByTenant($tenantId) as $c) {
            $balance = (float) $c['total_purchases'] - (float) $c['total_paid'];
            if ($balance > 0.009) {
                $receivables += $balance;
                $owingCustomers++;
            }
        }

        $payables = 0.0;
        foreach ((new SupplierRepository())->findAllByTenant($tenantId) as $s) {
            $owed = (float) $s['total_purchases'] - (float) $s['total_paid'];
            if ($owed > 0.009) $payables += $owed;
        }

        // ── Stock ──
        $stockValue = 0.0;
        $outOfStock = 0;
        $lowStock = 0;
        foreach ((new ProductRepository())->findAllByTenant($tenantId) as $p) {
            $stock = (int) $p['current_stock'];
            if ($stock > 0) $stockValue += $stock * (float) $p['cost'];

            if (!(int) $p['is_active']) continue;
            if ($stock <= 0) {
                $outOfStock++;
            } elseif ($stock <= (int) $p['min_threshold']) {
                $lowStock++;
            }
        }

        $lines = [];

        if ($this->can('view_sales')) {
        $lines[] = $fr
            ? "30 derniers jours : **{$this->dt($currentTotal)} HT** sur **$currentCount ventes**."
            : "Last 30 days: **{$this->dt($currentTotal)} excl. VAT** across **$currentCount sales**.";

        if ($previousTotal > 0.009) {
            $change = RevenueComparison::formatGrowth($rev['growth_percent']);

            $lines[] = $fr
                ? "30 jours précédents : **{$this->dt($previousTotal)} HT** sur **$previousCount ventes**, soit **$change**."
                : "Previous 30 days: **{$this->dt($previousTotal)} excl. VAT** across **$previousCount sales**, so **$change**.";
        } else {
            $lines[] = $fr
                ? 'Aucune vente sur les 30 jours précédents, pas de comparaison possible.'
                : 'No sales in the previous 30 days, so there is nothing to compare with.';
        }

        }

        if ($this->can('view_customers') || $this->can('view_suppliers')) {
            $lines[] = '';
            $lines[] = $fr ? '**Trésorerie**' : '**Cash position**';
        }
        if ($this->can('view_customers')) {
            $lines[] = $fr
                ? "- Créances : **{$this->dt($receivables)}** réparties sur **"
                    . $this->plural($owingCustomers, 'client', 'clients', $fr) . '**'
                : "- Receivables: **{$this->dt($receivables)}** from **"
                    . $this->plural($owingCustomers, 'customer', 'customers', $fr) . '**';
        }
        if ($this->can('view_suppliers')) {
            $lines[] = $fr
                ? "- Dettes fournisseurs : **{$this->dt($payables)}**"
                : "- Payables: **{$this->dt($payables)}**";
        }

        if ($this->can('view_products')) {
        $lines[] = '';
        $lines[] = '**Stock**';
        if ($this->can('manage_products')) {
        $lines[] = $fr
            ? "- Valeur du stock : **{$this->dt($stockValue)}**"
            : "- Stock value: **{$this->dt($stockValue)}**";
        }
        $lines[] = $fr
            ? '- En rupture : **' . $this->plural($outOfStock, 'produit', 'produits', $fr) . '**'
            : '- Out of stock: **' . $this->plural($outOfStock, 'product', 'products', $fr) . '**';
        $lines[] = $fr
            ? '- Sous le seuil : **' . $this->plural($lowStock, 'produit', 'produits', $fr) . '**'
            : '- Below threshold: **' . $this->plural($lowStock, 'product', 'products', $fr) . '**';
        }

        return implode("\n", $lines);
    }

    /// French treats zero as singular ("0 produit"), English does not.
    private function plural(int $count, string $one, string $many, bool $fr): string {
        $singular = $fr ? $count <= 1 : $count === 1;
        return $count . ' ' . ($singular ? $one : $many);
    }

    private function dt(float $value): string {
        // Same format as the app: 1 715.57 DT (non-breaking spaces).
        return number_format($value, 2, '.', "\u{00A0}") . "\u{00A0}DT";
    }
}
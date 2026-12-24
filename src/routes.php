<?php
$base = '/forever-one-backend/public/index.php/api/v1';

$router->post("$base/auth/login", [App\Controllers\AuthController::class, 'login']);
$router->post("$base/auth/refresh", [App\Controllers\AuthController::class, 'refresh']);

$router->get("$base/products", [App\Controllers\ProductController::class, 'index']);
$router->post("$base/products", [App\Controllers\ProductController::class, 'store']);

$router->get("$base/warehouses", [App\Controllers\WarehouseController::class, 'index']);

$router->post("$base/stock/movements", [App\Controllers\StockController::class, 'storeMovement']);
$router->get("$base/stock/movements", [App\Controllers\StockController::class, 'listMovements']);
$router->get("$base/customers", [App\Controllers\CustomerController::class, 'index']);
$router->post("$base/customers", [App\Controllers\CustomerController::class, 'store']);

$router->get("$base/suppliers", [App\Controllers\SupplierController::class, 'index']);
$router->post("$base/suppliers", [App\Controllers\SupplierController::class, 'store']);

$router->get("$base/sales", [App\Controllers\SaleController::class, 'index']);
$router->post("$base/sales", [App\Controllers\SaleController::class, 'store']);

$router->get("$base/purchases", [App\Controllers\PurchaseController::class, 'index']);
$router->post("$base/purchases", [App\Controllers\PurchaseController::class, 'store']);

$router->post("$base/payments", [App\Controllers\PaymentController::class, 'store']);
$router->get("$base/payments/sale-balance", [App\Controllers\PaymentController::class, 'saleBalance']);
$router->get("$base/payments/purchase-balance", [App\Controllers\PaymentController::class, 'purchaseBalance']);

$router->get("$base/dashboard", [App\Controllers\DashboardController::class, 'summary']);
$router->get("$base/notifications", [App\Controllers\NotificationController::class, 'index']);

$router->post("$base/documents/scan", [App\Controllers\DocumentController::class, 'scan']);
$router->post("$base/documents/confirm", [App\Controllers\DocumentController::class, 'confirm']);
$router->get("$base/documents", [App\Controllers\DocumentController::class, 'index']);

$router->post("$base/ai/chat", [App\Controllers\AiController::class, 'chat']);
$router->get("$base/ai/history", [App\Controllers\AiController::class, 'history']);

$router->get("$base/predictions/stock", [App\Controllers\PredictionController::class, 'stockForecast']);
$router->get("$base/predictions/dormant", [App\Controllers\PredictionController::class, 'dormantProducts']);
$router->get("$base/predictions/customers", [App\Controllers\PredictionController::class, 'customerScoring']);

$router->get("$base/audit", [App\Controllers\AuditController::class, 'index']);

$router->get("$base/reports/director", [App\Controllers\ReportController::class, 'directorReport']);

$router->get("$base/products/show", [App\Controllers\ProductController::class, 'show']);
$router->post("$base/products/update", [App\Controllers\ProductController::class, 'update']);
$router->post("$base/products/delete", [App\Controllers\ProductController::class, 'destroy']);

$router->get("$base/customers/show", [App\Controllers\CustomerController::class, 'show']);
$router->post("$base/customers/update", [App\Controllers\CustomerController::class, 'update']);
$router->post("$base/customers/delete", [App\Controllers\CustomerController::class, 'destroy']);

$router->get("$base/suppliers/show", [App\Controllers\SupplierController::class, 'show']);
$router->post("$base/suppliers/update", [App\Controllers\SupplierController::class, 'update']);
$router->post("$base/suppliers/delete", [App\Controllers\SupplierController::class, 'destroy']);

$router->get("$base/categories", [App\Controllers\CategoryController::class, 'index']);
$router->post("$base/categories", [App\Controllers\CategoryController::class, 'store']);
$router->post("$base/categories/update", [App\Controllers\CategoryController::class, 'update']);
$router->post("$base/categories/delete", [App\Controllers\CategoryController::class, 'destroy']);

$router->post("$base/purchases/receive", [App\Controllers\PurchaseController::class, 'receive']);

$router->get("$base/sales/show", [App\Controllers\SaleController::class, 'show']);
$router->post("$base/sales/update", [App\Controllers\SaleController::class, 'update']);
$router->post("$base/sales/cancel", [App\Controllers\SaleController::class, 'cancel']);
$router->post("$base/sales/notes", [App\Controllers\SaleController::class, 'notes']);
$router->get("$base/sales/credit-note", [App\Controllers\SaleController::class, 'creditNote']);

$router->get("$base/purchases/show", [App\Controllers\PurchaseController::class, 'show']);
$router->post("$base/purchases/update", [App\Controllers\PurchaseController::class, 'update']);
$router->post("$base/purchases/cancel", [App\Controllers\PurchaseController::class, 'cancel']);
$router->post("$base/purchases/notes", [App\Controllers\PurchaseController::class, 'notes']);

$router->post("$base/warehouses", [App\Controllers\WarehouseController::class, 'store']);
$router->post("$base/warehouses/update", [App\Controllers\WarehouseController::class, 'update']);
$router->post("$base/warehouses/delete", [App\Controllers\WarehouseController::class, 'destroy']);

$router->get("$base/company", [App\Controllers\CompanyController::class, 'show']);
$router->post("$base/company", [App\Controllers\CompanyController::class, 'update']);
$router->get("$base/sales/invoice", [App\Controllers\SaleController::class, 'invoice']);
$router->get("$base/users", [App\Controllers\UserController::class, 'index']);
$router->post("$base/users", [App\Controllers\UserController::class, 'store']);
$router->post("$base/users/update", [App\Controllers\UserController::class, 'update']);
$router->post("$base/users/delete", [App\Controllers\UserController::class, 'destroy']);
$router->post("$base/users/reset-password", [App\Controllers\UserController::class, 'resetPassword']);

$router->get("$base/profile", [App\Controllers\UserController::class, 'profile']);
$router->post("$base/profile", [App\Controllers\UserController::class, 'updateProfile']);
$router->post("$base/profile/password", [App\Controllers\UserController::class, 'changeOwnPassword']);

$router->post("$base/auth/register", [App\Controllers\RegisterController::class, 'register']);

$router->get("$base/ai/context", [App\Controllers\AiController::class, 'context']);

$router->get("$base/ai/health", [App\Controllers\AiController::class, 'health']);
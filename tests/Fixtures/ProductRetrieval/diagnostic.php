<?php

// Expected source ranges chosen from source before running the retrieval methods.
$route = 'routes/web.php';
$orderController = 'app/Http/Controllers/OrderController.php';
$order = 'app/Models/Order.php';
$user = 'app/Models/User.php';
$migration = 'database/migrations/2026_01_01_000001_create_orders_table.php';
$account = 'app/Http/Controllers/AccountController.php';
$payment = 'app/Http/Controllers/PaymentController.php';

return [
    'O1' => ['orders', 'OrderController::index', [[$orderController, 11, 14, 'OrderController::index query']]],
    'O2' => ['orders', 'Which route lists orders, which controller method handles it, and which middleware protects it?', [
        [$route, 6, 8, 'GET /orders, handler and auth'], [$orderController, 11, 14, 'OrderController::index query']]],
    'O3' => ['orders', 'Which table does Order use, and how is an order linked to a user in the model and migration?', [
        [$order, 10, 10, 'Order table'], [$order, 14, 17, 'Order::user'], [$migration, 13, 16, 'user_id, status and FK']]],
    'O4' => ['orders', 'Яке проміжне ПЗ захищає перегляд замовлень?', [
        [$route, 6, 8, 'GET /orders, handler and auth']]],
    'O5' => ['orders', 'Order::user and User::orders', [
        [$order, 14, 17, 'Order::user'], [$user, 16, 19, 'User::orders']]],
    'O6' => ['orders', 'Which middleware protects GET /orders?', [
        [$route, 6, 8, 'GET /orders, handler and auth']]],
    'S1' => ['synthetic', 'Where does registration happen?', [
        [$route, 7, 7, 'POST /signup'], [$account, 10, 13, 'AccountController::newAccount']]],
    'S2' => ['synthetic', 'How does authentication create and rotate a session?', [
        [$route, 8, 8, 'POST /signin'], [$account, 15, 19, 'AccountController::storeSession']]],
    'S3' => ['synthetic', 'PaymentController::charge', [
        [$payment, 6, 6, 'Payout import alias'], [$payment, 10, 12, 'constructor dependency'], [$payment, 14, 17, 'charge'],
        ['app/Http/Requests/CaptureRequest.php', 9, 12, 'rules'], ['app/Services/Settlement.php', 13, 16, 'settle'],
        ['app/Repositories/Ledger.php', 7, 10, 'record']]],
    'S4' => ['synthetic', 'Checkout::finish', [
        ['app/Services/Checkout.php', 10, 14, 'finish dispatches'], ['app/Events/PaidNotice.php', 5, 8, 'paid event'],
        ['app/Jobs/MakeInvoice.php', 9, 12, 'job handler'], ['app/Listeners/RecordReceipt.php', 9, 12, 'listener handler'],
        ['app/Providers/EventBindings.php', 13, 13, 'explicit Event::listen registration']]],
    'S5' => ['synthetic', 'How does authorization decide who can approve a payment?', [
        ['app/Policies/PaymentPolicy.php', 7, 10, 'approve'], ['app/Providers/AccessBindings.php', 13, 13, 'Gate::policy binding']]],
    'S6' => ['synthetic', 'What does staff middleware check for POST /charge?', [
        [$route, 9, 9, 'route middleware attachment'], ['bootstrap/app.php', 8, 10, 'staff alias'],
        ['app/Http/Middleware/StaffOnly.php', 7, 11, 'handle and 403']]],
    'S7' => ['synthetic', 'Which frontend calls charge and which field does checkout submit?', [
        ['resources/js/checkout.ts', 1, 3, 'submitCapture request'], ['resources/views/checkout.blade.php', 1, 3, 'form field']]],
    'S8' => ['synthetic', 'LongReport::renderRollup', [
        ['app/Reports/LongReport.php', 7, 9, 'signature and total initialization'],
        ['app/Reports/LongReport.php', 129, 130, 'return and method closure']]],
    'S9' => ['synthetic', 'CompactReport::threshold', [
        ['app/Reports/CompactReport.php', 10, 10, 'threshold value']]],
    'S10' => ['synthetic', 'How is invoice_after_capture configured for settlement?', [
        ['config/settlement.php', 3, 6, 'rounding and invoice flag']]],
    'S11' => ['synthetic', 'Звідки викликається Settlement::settle і де зберігається сума?', [
        [$payment, 14, 17, 'charge'], ['app/Services/Settlement.php', 13, 16, 'settle'],
        ['app/Repositories/Ledger.php', 7, 10, 'record']]],
    'S12' => ['synthetic', 'offline_receipts archived_at', [
        ['resources/fixtures/schema.sql', 1, 4, 'receipt table and archived_at']]],
];

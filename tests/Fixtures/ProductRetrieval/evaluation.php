<?php

// Frozen before Keyword V2. These questions are evaluated separately from the audit cases.
return [
    'E01' => ['orders', 'Show App\Http\Controllers\OrderController::index.', [
        ['app/Http/Controllers/OrderController.php', 11, 14, 'Exact controller action'],
    ], 'en', true],
    'E02' => ['orders', 'Що виконує App\Models\User::orders?', [
        ['app/Models/User.php', 16, 19, 'Inverse relationship'],
    ], 'uk', true],
    'E03' => ['orders', 'Який обробник викликається для GET /orders?', [
        ['routes/web.php', 6, 8, 'Route points to the action'],
        ['app/Http/Controllers/OrderController.php', 11, 14, 'Handler implementation'],
    ], 'uk', false],
    'E04' => ['orders', 'Explain the foreign key in database/migrations/2026_01_01_000001_create_orders_table.php.', [
        ['database/migrations/2026_01_01_000001_create_orders_table.php', 13, 16, 'Local column and referenced key'],
    ], 'en', true],
    'E05' => ['orders', 'Як пов’язані моделі Order і User?', [
        ['app/Models/Order.php', 14, 17, 'Order::user'],
        ['app/Models/User.php', 16, 19, 'User::orders'],
    ], 'uk', false],
    'E06' => ['synthetic', 'Як відбувається реєстрація нового облікового запису?', [
        ['routes/web.php', 7, 7, 'Signup endpoint'],
        ['app/Http/Controllers/AccountController.php', 10, 13, 'Account creation implementation'],
    ], 'uk', false],
    'E07' => ['synthetic', 'Which endpoint accepts sign-in and regenerates the session?', [
        ['routes/web.php', 8, 8, 'Signin endpoint'],
        ['app/Http/Controllers/AccountController.php', 15, 19, 'Credentials and session regeneration'],
    ], 'en', false],
    'E08' => ['synthetic', 'Де визначений параметр invoice_after_capture?', [
        ['config/settlement.php', 3, 6, 'Configuration declaration'],
    ], 'uk', true],
    'E09' => ['synthetic', 'Яке проміжне ПЗ захищає POST /charge і як задано псевдонім staff?', [
        ['routes/web.php', 9, 9, 'Route middleware'],
        ['bootstrap/app.php', 8, 10, 'Alias registration'],
        ['app/Http/Middleware/StaffOnly.php', 7, 11, 'Staff check'],
    ], 'uk', false],
    'E10' => ['synthetic', 'Find CaptureRequest::rules and the action that consumes CaptureRequest.', [
        ['app/Http/Requests/CaptureRequest.php', 9, 12, 'Amount validation'],
        ['app/Http/Controllers/PaymentController.php', 14, 17, 'Action consuming validated input'],
    ], 'en', true],
    'E11' => ['synthetic', 'After Checkout::finish, where is PaidNotice handled and registered?', [
        ['app/Services/Checkout.php', 10, 14, 'Event emission'],
        ['app/Listeners/RecordReceipt.php', 9, 12, 'Listener method'],
        ['app/Providers/EventBindings.php', 13, 13, 'Listener registration'],
    ], 'en', false],
    'E12' => ['synthetic', 'Where is the policy binding declared in app/Providers/AccessBindings.php?', [
        ['app/Providers/AccessBindings.php', 13, 13, 'Gate::policy declaration'],
    ], 'en', true],
    'E13' => ['synthetic', 'Which checkout form submits amount to /charge?', [
        ['resources/views/checkout.blade.php', 1, 3, 'Non-PHP form evidence'],
    ], 'en', false],
    'E14' => ['synthetic', 'Where are Kafka consumer offsets committed?', [], 'en', false],
    'E15' => ['orders', 'Де налаштовано реплікацію Cassandra?', [], 'uk', false],
];

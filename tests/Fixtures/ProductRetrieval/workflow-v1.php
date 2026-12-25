<?php

$order = ['app/Http/Controllers/OrderController.php', 8, 15, 'Validate, persist and dispatch'];
$orderEntry = ['routes/web.php', 6, 6, 'POST orders'];
$job = ['app/Jobs/ReserveInventory.php', 9, 12, 'Write the reservation'];
$listener = ['app/Listeners/RecordOrder.php', 6, 9, 'Record the placed order'];
$grantEntry = ['routes/web.php', 7, 7, 'POST grant applications'];
$reviewEntry = ['routes/web.php', 8, 8, 'Authorized review route'];
$grant = ['app/Http/Controllers/GrantApplicationController.php', 6, 10, 'Validate and store a submission'];
$review = ['app/Http/Controllers/ReviewController.php', 6, 11, 'Authorize and record a decision'];
$registration = ['app/Http/Controllers/AccountController.php', 8, 11, 'Register the user'];
$login = ['app/Http/Controllers/AccountController.php', 12, 15, 'Authenticate credentials'];
$reset = ['app/Http/Controllers/AccountController.php', 16, 19, 'Send the password recovery link'];
$sort = ['app/Http/Controllers/RecordController.php', 6, 9, 'Sort by creation time'];

return [
    'development' => [
        'A' => ['commerce', 'Tell the flow of processing order', [$orderEntry, $order, $job, $listener], 'natural', null],
        'B' => ['applications', 'Tell the flow of processing order', [], 'ambiguous', 'no_evidence'],
        'C1' => ['applications', 'How are grant applications processed?', [$grantEntry, $reviewEntry, $grant, $review], 'natural', null],
        'C2' => ['applications', 'What happens after submitting an application?', [$grantEntry, $reviewEntry, $grant, $review], 'natural', null],
        'C3' => ['applications', 'Explain the application review process.', [$reviewEntry, $review], 'natural', null],
        'C4' => ['applications', 'Як обробляються заявки на грант?', [$grantEntry, $reviewEntry, $grant, $review], 'natural', null],
        'C5' => ['applications', 'Що відбувається після подання заявки?', [$grantEntry, $reviewEntry, $grant, $review], 'natural', null],
        'C6' => ['applications', 'Як адміністратор розглядає заявку?', [$reviewEntry, $review], 'natural', null],
        'D' => ['applications', 'How are records ordered and sorted?', [$sort], 'natural', null],
        'E' => ['commerce', 'Explain the workflow.', [], 'ambiguous', 'ambiguous'],
    ],
    'held_out' => [
        'H01' => ['commerce', 'Walk through an order from placement to inventory reservation.', [$orderEntry, $order, $job], 'natural', null],
        'H02' => ['commerce', 'Як обробляється замовлення після створення?', [$orderEntry, $order, $job], 'natural', null],
        'H03' => ['commerce', 'Where are orders saved and what gets queued afterwards?', [$order, $job], 'natural', null],
        'H04' => ['commerce', 'What listens for the order event?', [$order, $listener], 'natural', null],
        'H05' => ['commerce', 'Як черга резервує товар для замовлення?', [$order, $job], 'natural', null],
        'H06' => ['applications', 'Describe the lifecycle of a submitted grant application.', [$grantEntry, $grant, $review], 'natural', null],
        'H07' => ['applications', 'Як заявка проходить від подання до рішення?', [$grantEntry, $grant, $review], 'natural', null],
        'H08' => ['applications', 'How is an application approved or rejected?', [$reviewEntry, $review], 'natural', null],
        'H09' => ['applications', 'Як перевіряють дозвіл на розгляд заявки?', [$reviewEntry, $review], 'natural', null],
        'H10' => ['applications', 'How does a new user sign up?', [$registration], 'natural', null],
        'H11' => ['applications', 'Як зареєструвати нового користувача?', [$registration], 'natural', null],
        'H12' => ['applications', 'How does sign-in authenticate credentials?', [$login], 'natural', null],
        'H13' => ['applications', 'Де відбувається вхід користувача?', [$login], 'natural', null],
        'H14' => ['applications', 'How can someone recover a forgotten password?', [$reset], 'natural', null],
        'H15' => ['applications', 'Як відновити пароль?', [$reset], 'natural', null],
        'H16' => ['applications', 'How are submissions stored in the database?', [$grant], 'natural', null],
        'H17' => ['commerce', 'How is an order related to its customer?', [['app/Models/Order.php', 6, 9, 'Order relationship']], 'natural', null],
        'H18' => ['applications', 'Як відсортовані записи за датою?', [$sort], 'natural', null],
        'H19' => ['applications', 'How are recurring payments processed?', [], 'absent', 'no_evidence'],
        'H20' => ['commerce', 'How does the grant application review workflow work?', [], 'absent', 'no_evidence'],
        'H21' => ['commerce', 'What is the business process here?', [], 'ambiguous', 'ambiguous'],
        'H22' => ['commerce', 'Show OrderController::store.', [$order], 'exact', null],
        'H23' => ['applications', 'Show App\Http\Controllers\ReviewController::update.', [$review], 'exact', null],
        'H24' => ['commerce', 'Explain config/shipping.php.', [['config/shipping.php', 1, 1, 'Shipping configuration']], 'exact', null],
        'H25' => ['applications', 'Find AccountController::forgotPassword.', [$reset], 'exact', null],
        'H26' => ['applications', 'Where is config/workflow.php?', [['config/workflow.php', 1, 1, 'Workflow configuration']], 'exact', null],
        'H27' => ['commerce', 'Where is the return request validated and written?', [['app/Http/Controllers/ReturnController.php', 6, 10, 'Validate and persist a return']], 'natural', null],
        'H28' => ['applications', 'What happens after a refund is requested?', [], 'absent', 'no_evidence'],
        'H29' => ['commerce', 'Як слухач реагує на подію замовлення?', [$listener], 'natural', null],
        'H30' => ['applications', 'What is the review workflow for a grant proposal?', [$reviewEntry, $review], 'natural', null],
    ],
];

<?php

return [
    'commerce' => [
        'routes/web.php' => <<<'CODE'
<?php
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ReturnController;
use App\Http\Controllers\RecordController;
use Illuminate\Support\Facades\Route;
Route::post('/orders', [OrderController::class, 'store']);
Route::post('/returns', [ReturnController::class, 'store']);
Route::get('/records', [RecordController::class, 'index']);
CODE,
        'app/Http/Controllers/OrderController.php' => <<<'CODE'
<?php
namespace App\Http\Controllers;
use App\Models\Order;
use App\Jobs\ReserveInventory;
use App\Events\OrderPlaced;
final class OrderController
{
    public function store(\Illuminate\Http\Request $request): Order
    {
        $values = $request->validate(['product_id' => 'required', 'quantity' => 'required|integer']);
        $order = Order::create($values + ['status' => 'pending']);
        ReserveInventory::dispatch($order->id);
        event(new OrderPlaced($order->id));
        return $order;
    }
}
CODE,
        'app/Http/Controllers/ReturnController.php' => <<<'CODE'
<?php
namespace App\Http\Controllers;
use App\Models\ReturnRequest;
final class ReturnController
{
    public function store(\Illuminate\Http\Request $request): ReturnRequest
    {
        $data = $request->validate(['order_id' => 'required']);
        return ReturnRequest::create($data + ['status' => 'received']);
    }
}
CODE,
        'app/Http/Controllers/RecordController.php' => <<<'CODE'
<?php
namespace App\Http\Controllers;
use App\Models\Order;
final class RecordController
{
    public function index()
    {
        return Order::query()->orderBy('created_at')->orderByDesc('id')->get();
    }
}
CODE,
        'app/Models/Order.php' => <<<'CODE'
<?php
namespace App\Models;
final class Order extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'orders';
    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
CODE,
        'app/Models/Customer.php' => '<?php namespace App\Models; final class Customer extends \Illuminate\Database\Eloquent\Model {}',
        'app/Models/ReturnRequest.php' => '<?php namespace App\Models; final class ReturnRequest extends \Illuminate\Database\Eloquent\Model {}',
        'app/Jobs/ReserveInventory.php' => <<<'CODE'
<?php
namespace App\Jobs;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Contracts\Queue\ShouldQueue;
final class ReserveInventory implements ShouldQueue
{
    use Dispatchable;
    public function __construct(public int $orderId) {}
    public function handle(): void
    {
        \Illuminate\Support\Facades\DB::table('inventory_reservations')->insert(['order_id' => $this->orderId]);
    }
}
CODE,
        'app/Events/OrderPlaced.php' => '<?php namespace App\Events; final class OrderPlaced { public function __construct(public int $orderId) {} }',
        'app/Listeners/RecordOrder.php' => <<<'CODE'
<?php
namespace App\Listeners;
use App\Events\OrderPlaced;
final class RecordOrder
{
    public function handle(OrderPlaced $event): void
    {
        \Illuminate\Support\Facades\DB::table('activity')->insert(['order_id' => $event->orderId]);
    }
}
CODE,
        'config/shipping.php' => "<?php return ['carrier' => 'ground', 'region' => 'domestic'];",
    ],
    'applications' => [
        'routes/web.php' => <<<'CODE'
<?php
use App\Http\Controllers\GrantApplicationController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\RecordController;
use Illuminate\Support\Facades\Route;
Route::post('/grant-applications', [GrantApplicationController::class, 'store']);
Route::patch('/admin/applications', [ReviewController::class, 'update'])->middleware('can:review-applications');
Route::post('/register', [AccountController::class, 'register']);
Route::post('/login', [AccountController::class, 'login']);
Route::post('/forgot-password', [AccountController::class, 'forgotPassword']);
Route::get('/records', [RecordController::class, 'index']);
CODE,
        'app/Models/GrantApplication.php' => <<<'CODE'
<?php
namespace App\Models;
final class GrantApplication extends \Illuminate\Database\Eloquent\Model
{
    protected $table = 'grant_applications';
    public function applicant()
    {
        return $this->belongsTo(User::class);
    }
}
CODE,
        'app/Models/User.php' => '<?php namespace App\Models; final class User extends \Illuminate\Database\Eloquent\Model {}',
        'app/Http/Controllers/GrantApplicationController.php' => <<<'CODE'
<?php
namespace App\Http\Controllers;
use App\Models\GrantApplication;
final class GrantApplicationController
{
    public function store(\Illuminate\Http\Request $request): GrantApplication
    {
        $fields = $request->validate(['proposal' => 'required|string']);
        return GrantApplication::create($fields + ['status' => 'submitted']);
    }
}
CODE,
        'app/Http/Controllers/ReviewController.php' => <<<'CODE'
<?php
namespace App\Http\Controllers;
use App\Models\GrantApplication;
final class ReviewController
{
    public function update(\Illuminate\Http\Request $request, GrantApplication $application): void
    {
        $this->authorize('review', $application);
        $fields = $request->validate(['status' => 'required|in:approved,rejected']);
        $application->update($fields);
    }
}
CODE,
        'app/Http/Controllers/RecordController.php' => <<<'CODE'
<?php
namespace App\Http\Controllers;
use App\Models\GrantApplication;
final class RecordController
{
    public function index()
    {
        return GrantApplication::query()->orderBy('created_at')->get();
    }
}
CODE,
        'app/Http/Controllers/AccountController.php' => <<<'CODE'
<?php
namespace App\Http\Controllers;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Password;
final class AccountController
{
    public function register(\Illuminate\Http\Request $request): User
    {
        return User::create($request->validate(['email' => 'required|email']));
    }
    public function login(\Illuminate\Http\Request $request): bool
    {
        return Auth::attempt($request->only(['email', 'password']));
    }
    public function forgotPassword(\Illuminate\Http\Request $request): void
    {
        Password::sendResetLink($request->only('email'));
    }
}
CODE,
        'database/migrations/2026_01_02_000000_create_media_table.php' => <<<'CODE'
<?php
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
Schema::create('media', function (Blueprint $table) {
    $table->integer('order_column')->nullable();
});
CODE,
        'config/workflow.php' => "<?php return ['review_window' => 14];",
    ],
];

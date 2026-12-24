<?php

// Synthetic static input for the isolated diagnostic suite. None of these files is executed.
$files = [
    'routes/web.php' => <<<'PHP'
<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\PaymentController;
use Illuminate\Support\Facades\Route;

Route::post('/signup', [AccountController::class, 'newAccount']);
Route::post('/signin', [AccountController::class, 'storeSession']);
Route::post('/charge', [PaymentController::class, 'charge'])->middleware('staff');
PHP,
    'bootstrap/app.php' => <<<'PHP'
<?php

use App\Http\Middleware\StaffOnly;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['staff' => StaffOnly::class]);
    })
    ->create();
PHP,
    'app/Http/Middleware/StaffOnly.php' => <<<'PHP'
<?php

namespace App\Http\Middleware;

class StaffOnly
{
    public function handle($request, $next)
    {
        abort_unless($request->user()->is_staff, 403);
        return $next($request);
    }
}
PHP,
    'app/Http/Controllers/AccountController.php' => <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use Illuminate\Support\Facades\Auth;

class AccountController
{
    public function newAccount($request)
    {
        return Customer::create($request->only('email'));
    }

    public function storeSession($request)
    {
        Auth::attempt($request->only('email', 'password'));
        $request->session()->regenerate();
    }
}
PHP,
    'app/Http/Controllers/PaymentController.php' => <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Http\Requests\CaptureRequest;
use App\Services\Settlement as Payout;

class PaymentController
{
    public function __construct(private Payout $payout)
    {
    }

    public function charge(CaptureRequest $request)
    {
        return $this->payout->settle($request->validated());
    }
}
PHP,
    'app/Http/Requests/CaptureRequest.php' => <<<'PHP'
<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CaptureRequest extends FormRequest
{
    public function rules(): array
    {
        return ['amount' => ['required', 'integer', 'min:1']];
    }
}
PHP,
    'app/Services/Settlement.php' => <<<'PHP'
<?php

namespace App\Services;

use App\Repositories\Ledger;

class Settlement
{
    public function __construct(private Ledger $ledger)
    {
    }

    public function settle(array $payload)
    {
        return $this->ledger->record($payload['amount']);
    }
}
PHP,
    'app/Repositories/Ledger.php' => <<<'PHP'
<?php

namespace App\Repositories;

class Ledger
{
    public function record(int $amount)
    {
        return PaymentRow::create(['amount' => $amount]);
    }
}
PHP,
    'app/Services/Checkout.php' => <<<'PHP'
<?php

namespace App\Services;

use App\Events\PaidNotice;
use App\Jobs\MakeInvoice;

class Checkout
{
    public function finish(): void
    {
        event(new PaidNotice());
        dispatch(new MakeInvoice());
    }
}
PHP,
    'app/Events/PaidNotice.php' => <<<'PHP'
<?php

namespace App\Events;

class PaidNotice
{
    public string $marker = 'paid';
}
PHP,
    'app/Jobs/MakeInvoice.php' => <<<'PHP'
<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;

class MakeInvoice implements ShouldQueue
{
    public function handle(): void
    {
        InvoiceWriter::write();
    }
}
PHP,
    'app/Listeners/RecordReceipt.php' => <<<'PHP'
<?php

namespace App\Listeners;

use App\Events\PaidNotice;

class RecordReceipt
{
    public function handle(PaidNotice $notice): void
    {
        ReceiptWriter::write($notice->marker);
    }
}
PHP,
    'app/Providers/EventBindings.php' => <<<'PHP'
<?php

namespace App\Providers;

use App\Events\PaidNotice;
use App\Listeners\RecordReceipt;
use Illuminate\Support\Facades\Event;

class EventBindings
{
    public function boot(): void
    {
        Event::listen(PaidNotice::class, RecordReceipt::class);
    }
}
PHP,
    'app/Providers/AccessBindings.php' => <<<'PHP'
<?php

namespace App\Providers;

use App\Models\PaymentRow;
use App\Policies\PaymentPolicy;
use Illuminate\Support\Facades\Gate;

class AccessBindings
{
    public function boot(): void
    {
        Gate::policy(PaymentRow::class, PaymentPolicy::class);
    }
}
PHP,
    'app/Policies/PaymentPolicy.php' => <<<'PHP'
<?php

namespace App\Policies;

class PaymentPolicy
{
    public function approve($user, $payment): bool
    {
        return $payment->reviewer_id === $user->id;
    }
}
PHP,
    'config/settlement.php' => <<<'PHP'
<?php

return [
    'rounding' => 'nearest_cent',
    'invoice_after_capture' => true,
];
PHP,
    'resources/js/checkout.ts' => <<<'TS'
export async function submitCapture(amount: number) {
    return fetch('/charge', { method: 'POST', body: JSON.stringify({ amount }) });
}
TS,
    'resources/views/checkout.blade.php' => <<<'BLADE'
<form action="/charge" method="post">
    <input name="amount">
</form>
BLADE,
    'resources/fixtures/schema.sql' => <<<'SQL'
CREATE TABLE offline_receipts (
    receipt_id bigint PRIMARY KEY,
    archived_at timestamp
);
SQL,
    '.env.example' => "SYNTHETIC_ONLY=none\n",
];
$files['app/Reports/LongReport.php'] = "<?php\n\nnamespace App\\Reports;\n\nclass LongReport\n{\n    public function renderRollup(): int\n    {\n        \$total = 7;\n"
    .str_repeat("        // This synthetic narrative is deliberately long to model a generated report implementation.\n", 119)
    ."        return \$total;\n    }\n}\n";
$files['app/Reports/CompactReport.php'] = "<?php\n\nnamespace App\\Reports;\n\nclass CompactReport\n{\n    public function threshold(): int\n    {\n"
    .'        // '.str_repeat('neutral ', 487)."\n        return 50;\n    }\n}\n";

return array_map(static fn (string $source): string => rtrim($source, "\n")."\n", $files);

<?php

declare(strict_types=1);

// Tests the real controller and view with deterministic request/model doubles.
namespace CodeIgniter\HTTP {
    interface ResponseInterface {}
}

namespace App\Controllers {
    class Secure_Controller
    {
        public object $request;
        public object $response;
        public object $session;
        public object $employee;

        public function __construct(string $module) {}
    }
}

namespace {
    use App\Controllers\Collections;
    use App\Models\Customer;
    use CodeIgniter\HTTP\ResponseInterface;

    final class FormResponse implements ResponseInterface
    {
        public int $status = 200;
        public string $body = '';
        public string $location = '';

        public function setHeader(string $name, string $value): self { return $this; }
        public function setStatusCode(int $status): self { $this->status = $status; return $this; }
        public function setBody(string $body): self { $this->body = $body; return $this; }
        public function to(string $location, int $status): self { $this->location = $location; return $this->setStatusCode($status); }
    }

    function config(string $class): object { return (object) ['settings' => ['pos_payment_bank_enabled' => 'on']]; }
    function env(string $key, mixed $default): mixed { return $default; }
    function site_url(string $path): string { return '/' . $path; }
    function base_url(string $path): string { return '/' . $path; }
    function lang(string $key): string { return $key; }
    function esc(mixed $value, string $context = 'html'): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function redirect(): FormResponse { return new FormResponse(); }
    function log_message(string $level, string $msg, array $data): void {}
    function form_open(string $path, array $attrs): string { return '<form action="' . esc(site_url($path)) . '" id="' . esc($attrs['id']) . '">'; }
    function form_close(): string { return '</form>'; }
    function view(string $path, array $data = []): string
    {
        if (str_starts_with($path, 'partial/')) {
            return '';
        }
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__, 2) . '/app/Views/' . $path . '.php';
        return ob_get_clean();
    }
    function model(string $class): object
    {
        if ($class === Customer::class) {
            return new class {
                public function getInfo(int $id): object { return (object) ['first_name' => 'عميل', 'last_name' => 'اختباري']; }
            };
        }
        return $GLOBALS['ledger'];
    }
    function check(bool $ok, string $label): void
    {
        if (!$ok) {
            throw new RuntimeException($label);
        }
        echo "PASS $label\n";
    }

    require dirname(__DIR__, 2) . '/app/Libraries/SaleTenderPolicy.php';
    require dirname(__DIR__, 2) . '/app/Controllers/Collections.php';
    $GLOBALS['ledger'] = new class {
        public int $calls = 0;
        public ?Throwable $failure = null;
        public string $balance = '400.00';
        public function details(int $id, bool $opening): array
        {
            return ['sale_id' => $id, 'opening_id' => $id, 'source_ref' => 'OPEN-1', 'balance' => $this->balance, 'customer_id' => 5];
        }
        public function record(mixed ...$args): int {
            $this->calls++;
            if ($this->failure) {
                throw $this->failure;
            }
            return 42;
        }
    };
    $controller = new Collections();
    $controller->request = new class {
        public array $post;
        public function getPost(string $name): mixed { return $this->post[$name] ?? null; }
    };
    $controller->employee = new class {
        public bool $allowed = true;
        public function has_grant(string $grant, int $id): bool { return $this->allowed; }
    };
    $controller->session = new class {
        public function get(string $name): int { return 3; }
    };
    $key = '9bbe94a0-8954-4740-8fbe-7a961ac7588c';
    $post = ['collection_form' => '1', 'request_key' => $key, 'amount' => '50.25',
        'channel' => 'bank', 'reference_code' => '<BANK>&', 'confirmed_received' => '1'];
    $submit = static function (array $draft, bool $opening = false) use ($controller): FormResponse {
        $controller->response = new FormResponse();
        $controller->request->post = $draft;
        return $opening ? $controller->postOpening(8) : $controller->postCollect(8);
    };

    $controller->employee->allowed = false;
    check($submit($post)->status === 403 && $ledger->calls === 0, 'authorization precedes all payment processing');
    $controller->employee->allowed = true;
    $required = $submit(array_diff_key($post, ['confirmed_received' => true]));
    check($required->status === 400 && str_contains($required->body, 'Collections.confirm_required') && $ledger->calls === 0,
        'bank confirmation is required before recording');
    $ledger->failure = new DomainException('balance');
    $draft = $submit($post, true);
    check($draft->status === 409 && str_contains($draft->body, 'Collections.balance_exceeded')
        && str_contains($draft->body, '/collections/opening/8') && str_contains($draft->body, $key)
        && str_contains($draft->body, 'value="50.25"') && str_contains($draft->body, '&lt;BANK&gt;&amp;')
        && str_contains($draft->body, '/customers/statement/5'), 'opening balance form retains and escapes draft on conflict');
    check($submit(array_diff_key($post, ['collection_form' => true]))->body === 'Collections.balance_exceeded',
        'legacy non-UI callers retain the same status and error body');
    $ledger->failure = new DomainException('conflict');
    $conflict = $submit($post);
    check($conflict->status === 409 && !str_contains($conflict->body, 'name="request_key"')
        && str_contains($conflict->body, 'CustomerExperience.restart'), 'conflicting request explicitly reopens a new form');
    $ledger->failure = new RuntimeException('temporarily unavailable');
    $ledger->balance = '0.00';
    $retry = $submit($post);
    check($retry->status === 503 && str_contains($retry->body, 'Collections.retry_same')
        && str_contains($retry->body, $key) && !str_contains($retry->body, 'max="0.00"'),
        'uncertain response permits retry with the original key even after balance reached zero');
    $ledger->failure = null;
    $success = $submit($post);
    check($success->status === 303 && $success->location === '/collections/receipt/42', 'successful submission redirects to its receipt');
}

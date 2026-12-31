<?php

namespace App\Controllers;

use App\Libraries\GridDocument;
use App\Libraries\ItemUnitMath;
use App\Libraries\PurchaseFx;
use App\Libraries\PurchaseInvoiceInput;
use App\Libraries\PurchasePrint;
use App\Models\Item;
use App\Models\ItemUnitProfile;
use App\Models\PurchaseCurrencyInvoice;
use App\Models\PurchaseFxRate;
use App\Models\Quick_receipt;
use App\Models\Stock_location;
use App\Models\Supplier;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use Throwable;

class Quick_receipts extends Secure_Controller
{
    private Quick_receipt $receipts;
    private Stock_location $locations;

    public function __construct()
    {
        parent::__construct('receivings');
        $this->receipts  = model(Quick_receipt::class);
        $this->locations = model(Stock_location::class);
    }

    public function getIndex(): ResponseInterface|string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $locations = $this->locations->get_allowed_locations('receivings');
        $native    = GridDocument::requested();
        $receipts  = $this->receipts->recent(array_keys($locations), $native ? GridDocument::LIMIT + 1 : 100);
        if ($native) {
            $arabic        = str_starts_with(current_language_code(), 'ar');
            $labels        = $arabic ? ['مرجع سطر التوريد', 'الحالة'] : ['Delivery-line reference', 'State'];
            $labelsByState = $arabic ? ['draft' => 'مسودة', 'received' => 'مستلم', 'reversed' => 'معكوس'] : ['draft' => 'Draft', 'received' => 'Received', 'reversed' => 'Reversed'];

            return GridDocument::respond(
                $this->response,
                $arabic ? 'الاستلامات' : 'Receipts',
                $labels,
                array_map(static fn ($row) => ['#' . $row['quick_receipt_id'] . ' · ' . $row['receiving_reference'], $labelsByState[$row['state']] ?? $row['state']], $receipts),
            );
        }
        if ($this->json()) {
            return $this->response->setJSON(['receipts' => $receipts]);
        }

        return $this->page(['locations' => $locations, 'receipts' => $receipts, 'receipt' => null]);
    }

    public function getView(int $id = NEW_ENTRY): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try {
            $receipt = $this->visible($id);
            $lines = $this->receipts->invoiceLines($id);
            if ($this->json()) {
                return $this->response->setJSON(['receipt' => $receipt, 'invoice_lines' => $lines]);
            }

            return $this->page(['receipt' => $receipt, 'invoiceLines' => $lines]);
        } catch (DomainException $e) {
            return $this->failure($e->getMessage());
        }
    }

    public function getStockMatches(): ResponseInterface
    {
        $term    = $this->lookupTerm();
        $matches = $term === null ? [] : model(Item::class)->get_stock_search_suggestions(
            $term,
            ['is_deleted' => false, 'search_custom' => false],
            true,
            15,
        );

        $profiles = model(ItemUnitProfile::class)->forItems(array_map(static fn ($entry) => (int) $entry['value'], $matches));

        foreach ($matches as &$match) {
            $profile = $profiles[(int) $match['value']] ?? null;
            if ($profile) {
                $snapshot = ItemUnitProfile::snapshot($profile, $profile['purchase_key']);
                $match['label'] .= ' · ' . $snapshot['label'] . ' ×' . ItemUnitMath::compact($snapshot['factor']);
            }
        }
        unset($match);

        return $this->response->setHeader('Cache-Control', 'private, no-store')->setJSON($matches);
    }

    public function getSupplierMatches(): ResponseInterface
    {
        $term = $this->lookupTerm();
        $matches = $term === null ? [] : model(Supplier::class)->get_search_suggestions($term, 15, true);

        return $this->response->setHeader('Cache-Control', 'private, no-store')->setJSON($matches);
    }

    private function lookupTerm(): ?string
    {
        $term = $this->request->getGet('term');

        return is_string($term) && mb_check_encoding($term, 'UTF-8')
            && mb_strlen(trim($term)) >= 2 && mb_strlen(trim($term)) <= 60
            && $this->locations->get_allowed_locations('receivings') !== [] ? trim($term) : null;
    }

    public function postDraft(): string|ResponseInterface
    {
        return $this->execute(function (): int {
            $supplier = $this->id('supplier_id');
            $item = $this->id('item_id');
            $location = $this->id('location_id');
            if (!$this->locations->is_allowed_location($location, 'receivings')) {
                throw new DomainException('forbidden');
            }
            $reference = $this->label('receiving_reference', 80);
            $units = $this->decimal('units_received', 12, 3, false);
            $cost = $this->optionalCost();
            $submitted = $this->request->getPost('effective_at');
            $event = is_string($submitted) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $submitted) : false;
            if ($event === false || $event->format('Y-m-d\TH:i') !== $submitted
                || $event->format('Y-m-d') < date('Y-m-d', strtotime('-7 days')) || $event > new DateTimeImmutable()) {
                throw new DomainException('invalid_date');
            }

            return $this->receipts->createDraft($supplier, $item, $location, $reference,
                $units, $event->format('Y-m-d H:i:s'), $cost, $this->employeeId());
        });
    }

    public function postAuthorise(int $id): string|ResponseInterface
    {
        return $this->execute(function () use ($id): int {
            $this->mayManage($id);
            $this->receipts->authorise($id, $this->employeeId(), $this->employee->isAdmin($this->employeeId()),
                $this->request->getPost('historical_reason') !== null ? $this->label('historical_reason', 250) : null);

            return $id;
        });
    }

    public function postInvoice(int $id): string|ResponseInterface
    {
        return $this->execute(function () use ($id): int {
            $this->mayManage($id);
            $reference = $this->label('invoice_reference', 80);
            $date = $this->label('invoice_date', 10);
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($parsed === false || $parsed->format('Y-m-d') !== $date || $date > date('Y-m-d') || $date < '2000-01-01') {
                throw new DomainException('invalid_date');
            }
            $quantity = $this->decimal('base_quantity', 12, 3, false);
            $currency = $this->request->getPost('purchase_currency');
            $purchase = null;
            if ($currency !== null && $currency !== '') {
                if (!$this->canPurchaseInvoice()) {
                    throw new DomainException('forbidden');
                }
                if (!is_string($currency)) {
                    throw new DomainException('invalid');
                }
                $purchase = [
                    'currency' => PurchaseFx::currency($currency),
                    'date' => $parsed,
                    'total' => PurchaseInvoiceInput::amount($this->request->getPost('purchase_invoice_total')),
                    'charges' => PurchaseInvoiceInput::amount($this->request->getPost('purchase_charges')),
                ];
                $reference = PurchaseInvoiceInput::reference($reference);
                $price = PurchaseInvoiceInput::amount($this->request->getPost('net_unit_price'), 8);
            } else {
                $price = $this->decimal('net_unit_price', 15, 4, true);
            }
            $this->receipts->allocateInvoice($id, $reference, $date, $quantity, $price, $this->employeeId(), $purchase);

            return $id;
        });
    }

    public function postReverseInvoice(int $id, int $lineId): string|ResponseInterface
    {
        return $this->execute(function () use ($id, $lineId): int {
            $this->mayManage($id);
            $credit = $this->label('credit_reference', 80);
            $reason = $this->label('reason', 250);
            $purchase = model(PurchaseCurrencyInvoice::class)->forQuickLine($lineId);
            if ($purchase !== null && !$this->canPurchaseInvoice()) {
                throw new DomainException('forbidden');
            }
            if ($purchase !== null && $this->request->getPost('full_purchase_invoice') === '1') {
                $this->receipts->reverseCurrencyInvoice($id, $lineId, $credit, $reason,
                    $this->employeeId(), $this->locations->get_allowed_locations('receivings'));
            } else {
                $this->receipts->reverseInvoiceLine($id, $lineId, $credit, $reason, $this->employeeId());
            }

            return $id;
        });
    }

    public function postReverse(int $id): string|ResponseInterface
    {
        return $this->execute(function () use ($id): int {
            $this->mayManage($id);
            $reason = $this->label('reason', 250);
            $this->receipts->reverse($id, $reason, $this->employeeId());

            return $id;
        });
    }

    private function visible(int $id): array
    {
        $receipt = $this->receipts->getReceipt($id);
        if ($receipt === null || !$this->locations->is_allowed_location((int) $receipt['location_id'], 'receivings')) {
            throw new DomainException('not_found');
        }

        return $receipt;
    }

    private function mayManage(int $id): void
    {
        if (!$this->canManage()) {
            throw new DomainException('forbidden');
        }
        $this->visible($id);
    }

    private function canManage(): bool
    {
        return $this->employee->has_grant('quick_receiving_manage', $this->employeeId());
    }

    private function canPurchaseInvoice(): bool
    {
        $actor = $this->employeeId();
        return $this->employee->isAdmin($actor) || $this->employee->has_grant(PurchaseFxRate::PERMISSION, $actor);
    }

    private function employeeId(): int
    {
        return (int) $this->employee->get_logged_in_employee_info()->person_id;
    }

    private function id(string $field): int
    {
        $value = $this->request->getPost($field);
        if (!is_string($value) || !preg_match('/\A[1-9][0-9]{0,9}\z/', $value) || (int) $value > 2147483647) {
            throw new DomainException('invalid');
        }

        return (int) $value;
    }

    private function label(string $field, int $max): string
    {
        $value = $this->request->getPost($field);
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
            || trim($value) === '' || mb_strlen(trim($value)) > $max || preg_match('/[[:cntrl:]]/', $value)) {
            throw new DomainException('invalid');
        }

        return trim($value);
    }

    private function decimal(string $field, int $whole, int $scale, bool $allowZero): string
    {
        $value = $this->request->getPost($field);
        if (!is_string($value) || !preg_match('/\A[0-9]{1,' . $whole . '}(?:\.[0-9]{1,' . $scale . '})?\z/', $value)
            || (!$allowZero && bccomp($value, '0', $scale) <= 0)) {
            throw new DomainException('invalid_quantity');
        }

        return bcadd($value, '0', $scale);
    }

    private function optionalCost(): ?string
    {
        $cost = $this->request->getPost('provisional_unit_cost');

        return $cost === null || $cost === '' ? null : $this->decimal('provisional_unit_cost', 15, 4, true);
    }

    private function execute(callable $action): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try {
            $id = $action();

            return $this->json() ? $this->response->setJSON(['id' => $id])
                : redirect()->to(site_url('quick_receipts/view/' . $id), 303);
        } catch (DomainException $e) {
            return $this->failure($e->getMessage());
        } catch (InvalidArgumentException) {
            return $this->failure('invalid');
        } catch (Throwable $e) {
            log_message('error', 'Quick receiving failed: {detail}', ['detail' => $e->getMessage()]);

            return $this->failure('write_failed');
        }
    }

    private function json(): bool
    {
        return $this->request->getGet('format') === 'json';
    }

    private function failure(string $key): string|ResponseInterface
    {
        $messages = [
            'invalid' => 422, 'invalid_date' => 422, 'invalid_quantity' => 422, 'not_found' => 404, 'forbidden' => 403,
            'reference_conflict' => 409, 'allocation_exceeds' => 409, 'state_conflict' => 409, 'linked_reversal' => 409, 'active_cost' => 409, 'historical_window' => 409, 'would_create_deficit' => 409,
            'purchase_rate_missing' => 422, 'invoice_amount_exceeds' => 422,
            'invoice_full_void_required' => 409, 'active_payment' => 409, 'write_failed' => 503,
        ];
        $this->response->setStatusCode($messages[$key] ?? 503);
        if ($this->json()) {
            return $this->response->setJSON(['error' => $key]);
        }

        return $this->page(['errorKey' => $key, 'receipt' => null, 'locations' => [], 'receipts' => []]);
    }

    private function page(array $data): string
    {
        $supplierName = $itemName = '';
        $nativeReceipt = null;
        if (isset($data['receipt'])) {
            $supplier = model(Supplier::class)->getInfo((int) $data['receipt']['supplier_id']);
            $item = model(Item::class)->getInfo((int) $data['receipt']['item_id']);
            $supplierName = (string) ($supplier->company_name ?? '');
            $itemName = (string) ($item->name ?? '');
            try {
                $location = $this->locations->get_allowed_locations('receivings')[(int) $data['receipt']['location_id']] ?? '';
                $nativeReceipt = PurchasePrint::quick($data['receipt'], $data['invoiceLines'] ?? [], $supplierName, $itemName, $location, config(OSPOS::class)->settings);
            } catch (Throwable $error) {
                log_message('error', 'Quick receipt PDF preparation failed.');
            }
        }

        return view('receivings/quick', $data + [
            'canManage' => $this->canManage(), 'canPurchaseInvoice' => $this->canPurchaseInvoice(),
            'supplierName' => $supplierName, 'itemName' => $itemName, 'nativeReceipt'=>$nativeReceipt,
            'canPrintInvoice'=>$this->canPurchaseInvoice() || $this->employee->has_grant(SupplierPayable::PERMISSION, $this->employeeId()),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\GridDocument;
use App\Libraries\PurchasePrint;
use App\Models\CashDrawer;
use App\Models\PurchaseCurrencyInvoice;
use App\Models\PurchaseFxRate;
use App\Models\Stock_location;
use App\Models\SupplierPayable;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;
use DomainException;
use InvalidArgumentException;
use Throwable;

class Supplier_payables extends Secure_Controller
{
    private SupplierPayable $ledger;

    public function __construct()
    {
        parent::__construct('receivings');
        $this->ledger = model(SupplierPayable::class);
    }

    public function getIndex(): ResponseInterface|string
    {
        if (!$this->authorized()) {
            return $this->response->setStatusCode(403);
        }
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $page     = max(1, min(10000, (int) $this->request->getGet('page')));
        $supplier = max(0, (int) $this->request->getGet('supplier'));
        $native   = GridDocument::requested();
        $rows     = $this->ledger->invoices($page, $supplier, $native ? GridDocument::LIMIT + 1 : null);
        if ($native) {
            $t       = static fn ($key) => lang('SupplierPayables.' . $key);
            $payload = array_map(static fn ($r) => [$r['company_name'], $r['invoice_reference'], $r['invoice_date'], $r['currency_code'], $r['invoice_total'], $t($r['terms_id'] !== null ? 'opened' : 'unopened')], $rows);

            return GridDocument::respond(
                $this->response,
                $t('title'),
                [$t('supplier'), $t('invoice_ref'), $t('invoice_date'), lang('FxRetail.currency'), $t('invoice_total'), lang('PurchaseFx.invoice_state')],
                $payload,
                [4],
                $supplier > 0 ? lang('Suppliers.supplier') . ' #' . $supplier : '',
            );
        }

        return view('receivings/supplier_payables', ['rows' => array_slice($rows, 0, 30), 'page' => $page, 'supplier' => $supplier, 'more' => count($rows) > 30]);
    }

    public function getInvoice(int $id): ResponseInterface|string
    {
        if (!$this->authorized()) {
            return $this->response->setStatusCode(403);
        }

        return $this->invoice($id);
    }

    public function getVoucher(int $id, int $payment): ResponseInterface|string
    {
        if (!$this->authorized()) {
            return $this->response->setStatusCode(403);
        }
        $invoice = $this->ledger->invoice($id);
        if ($invoice !== null) {
            $this->response->setHeader('Cache-Control', 'private, no-store');
            $history = $this->ledger->paymentHistory($id);

            foreach ($history as $row) {
                if ((int) $row['payment_id'] === $payment) {
                    $nativeReceipt = null;

                    try {
                        $nativeReceipt = PurchasePrint::voucher($invoice, $row, $history, config(OSPOS::class)->settings);
                    } catch (Throwable $error) {
                        log_message('error', 'Supplier voucher PDF preparation failed for {id}.', ['id' => $payment]);
                    }

                    return view('receivings/supplier_payment_voucher', ['invoice' => $invoice, 'payment' => $row, 'nativeReceipt' => $nativeReceipt]);
                }
            }
        }

        return $this->response->setStatusCode(404);
    }

    /**
     * Full historical invoice, including quick-receiving allocations across permitted locations.
     */
    public function getPurchaseDocument(int $id): ResponseInterface|string
    {
        $employee = (int) $this->session->get('person_id');
        if (!$this->authorized() && !$this->employee->has_grant(PurchaseFxRate::PERMISSION, $employee)) {
            return $this->response->setStatusCode(403);
        }
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $invoice = $this->ledger->invoice($id);
        if ($invoice === null) {
            return $this->response->setStatusCode(404);
        }
        $lines     = model(PurchaseCurrencyInvoice::class)->printLines($id);
        $locations = model(Stock_location::class);

        foreach ($lines as $line) {
            if (!$locations->is_allowed_location((int) $line['location_id'], 'receivings')) {
                return $this->response->setStatusCode(403);
            }
        }
        $nativeReceipt = null;

        try {
            $nativeReceipt = PurchasePrint::invoice($invoice, $lines, config(OSPOS::class)->settings);
        } catch (Throwable $error) {
            log_message('error', 'Purchase invoice PDF preparation failed for {id}.', ['id' => $id]);
        }
        $quick       = $this->request->getGet('quick');
        $backQuickId = null;
        if (is_string($quick) && ctype_digit($quick)) {
            foreach ($lines as $line) {
                if ((int) ($line['quick_receipt_id'] ?? 0) === (int) $quick && (int) $quick > 0) {
                    $backQuickId = (int) $quick;
                    break;
                }
            }
        }

        return view('receivings/purchase_invoice_document', [
            'invoice'     => $invoice, 'nativeReceipt' => $nativeReceipt, 'canOpenPayables' => $this->authorized(),
            'backQuickId' => $backQuickId,
        ]);
    }

    public function postOpen(int $id): ResponseInterface|string
    {
        return $this->mutate($id, 'open');
    }

    public function postPay(int $id): ResponseInterface|string
    {
        return $this->mutate($id, 'pay');
    }

    public function postReverse(int $id, int $payment): ResponseInterface|string
    {
        return $this->mutate($id, 'reverse', $payment);
    }

    private function mutate(int $id, string $action, int $payment = 0): ResponseInterface|string
    {
        if (!$this->authorized()) {
            return $this->response->setStatusCode(403);
        }
        $data     = $this->request->getPost();
        $field    = static fn (string $key): string => is_string($data[$key] ?? null) ? trim($data[$key]) : '';
        $employee = (int) $this->session->get('person_id');
        $key      = $field('request_key');
        $drawer   = $field('cash_up_id');
        if ($action === 'reverse' && !$this->mayUseCash()) {
            foreach ($this->ledger->paymentHistory($id) as $original) {
                if ((int) $original['payment_id'] === $payment && $original['payment_method'] === 'cash') {
                    return $this->response->setStatusCode(403);
                }
            }
        }
        if (($field('payment_method') === 'cash' || ($drawer !== '' && $drawer !== '0')) && !$this->mayUseCash()) {
            return $this->response->setStatusCode(403);
        }

        try {
            if ($action === 'reverse' && $drawer !== '' && !ctype_digit($drawer)) {
                throw new InvalidArgumentException('invalid_drawer');
            }
            $result = match ($action) {
                'open' => $this->ledger->open(
                    $id,
                    $field('due_date'),
                    $employee,
                    $key,
                    $field('invoice_amount') === '' && $field('first_payment_mode') !== '1' ? null : $this->ledger->paymentInput($data),
                ),
                'pay'     => $this->ledger->pay($id, $this->ledger->paymentInput($data), $employee, $key),
                'reverse' => $this->ledger->reverse($id, $payment, $field('payment_date'), (int) $drawer, $field('reason'), $employee, $key),
            };
        } catch (DomainException|InvalidArgumentException $e) {
            $this->response->setStatusCode($e instanceof InvalidArgumentException ? 422 : 409);

            return $this->invoice($id, $e->getMessage(), $action === 'reverse' ? [] : $data);
        }
        $this->session->setFlashdata('supplier_payment_saved', true);
        $destination = "supplier-payables/invoice/{$id}";

        return redirect()->to(site_url($result > 0 ? "{$destination}/voucher/{$result}" : $destination))->setStatusCode(303);
    }

    private function invoice(int $id, ?string $error = null, array $paymentDraft = []): ResponseInterface|string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $invoice = $this->ledger->invoice($id);
        if ($invoice === null) {
            return $this->response->setStatusCode(404);
        }
        $payments         = $this->ledger->paymentHistory($id);
        [$balance, $base] = $invoice['status'] === 'void' ? ['0.0000', '0.0000'] : SupplierPayable::balances($invoice, $payments);
        $reversed         = array_fill_keys(array_filter(array_column($payments, 'reversal_of_id')), true);

        return view('receivings/supplier_payable_invoice', [
            'invoice'             => $invoice, 'payments' => $payments, 'reversed' => $reversed,
            'balance'             => $balance, 'base' => $base, 'error' => $error, 'payment_draft' => $paymentDraft,
            'cash_drawers'        => $this->mayUseCash() ? $this->ledger->drawers() : [],
            'use_automatic_shift' => $this->mayUseCash() && (new CashDrawer(db_connect()))->enabled(),
            'saved'               => $this->session->getFlashdata('supplier_payment_saved'), 'today' => date('Y-m-d'),
        ]);
    }

    private function authorized(): bool
    {
        $id = (int) $this->session->get('person_id');

        return $this->employee->isAdmin($id) || $this->employee->has_grant(SupplierPayable::PERMISSION, $id);
    }

    private function mayUseCash(): bool
    {
        $id = (int) $this->session->get('person_id');

        return $this->employee->isAdmin($id) || $this->employee->has_module_grant('cashups', $id);
    }
}

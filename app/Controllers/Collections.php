<?php

namespace App\Controllers;

use App\Libraries\SaleTenderPolicy;
use App\Libraries\ReceiptPrint;
use App\Models\Customer;
use App\Models\Customer_collection;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;
use DomainException;
use InvalidArgumentException;
use Throwable;

class Collections extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('sales');
    }

    private function collector(): ?int
    {
        $id = (int)$this->session->get('person_id');
        return $id > 0 && $this->employee->has_grant('reports_sales', $id) ? $id : null;
    }

    public function getAccount(int $customerId): string|ResponseInterface
    {
        return $this->showCollection($customerId, false, true);
    }

    public function postAccount(int $customerId): ResponseInterface
    {
        return $this->saveCollection($customerId, false, true);
    }

    public function getCollect(int $saleId): string|ResponseInterface
    {
        return $this->showCollection($saleId, false);
    }

    public function getOpening(int $openingId): string|ResponseInterface
    {
        return $this->showCollection($openingId, true);
    }

    private function showCollection(int $saleId, bool $opening, bool $account = false): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if ($this->collector() === null) {
            return $this->response->setStatusCode(403);
        }
        $debt = $account ? model(Customer_collection::class)->account($saleId) : model(Customer_collection::class)->details($saleId, $opening);
        if ($debt === null) {
            return $this->response->setStatusCode(404);
        }
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $requestKey = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        return $this->collectionView($debt, $opening, $requestKey);
    }

    private function collectionView(array $debt, bool $opening, string $requestKey, array $draft = [], string $error = ''): string
    {
        $customer = model(Customer::class)->getInfo((int) $debt['customer_id']);
        $customerName = trim($customer->first_name . ' ' . $customer->last_name);
        $bankEnabled = SaleTenderPolicy::enabled(config(OSPOS::class)->settings, 'bank');
        $canOpenCustomer = $this->employee->has_grant('customers', $this->session->get('person_id'));
        return view('sales/collection', compact('debt', 'requestKey', 'opening', 'customerName', 'bankEnabled', 'draft', 'error', 'canOpenCustomer'));
    }

    public function postCollect(int $saleId): ResponseInterface
    {
        return $this->saveCollection($saleId, false);
    }

    public function postOpening(int $openingId): ResponseInterface
    {
        return $this->saveCollection($openingId, true);
    }

    private function saveCollection(int $saleId, bool $opening, bool $account = false): ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $employee = $this->collector();
        if ($employee === null) {
            return $this->response->setStatusCode(403);
        }
        $amount = $this->request->getPost('amount');
        $requestKey = $this->request->getPost('request_key');
        $channel = $this->request->getPost('channel') ?? 'cash';
        $reference = $this->request->getPost('reference_code') ?? '';
        if (!is_string($amount) || !is_string($requestKey) || !is_string($channel) || !is_string($reference)) {
            return $this->response->setStatusCode(400)->setBody(lang('Collections.invalid'));
        }
        $confirmed = $this->request->getPost('confirmed_received') === '1';
        $draft = compact('amount', 'channel', 'reference', 'confirmed');
        $showError = function (int $status, string $message) use ($saleId, $opening, $requestKey, $draft, $account): ResponseInterface {
            $this->response->setStatusCode($status);
            if ($this->request->getPost('collection_form') !== '1'
                || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $requestKey)) {
                return $this->response->setBody(lang($message));
            }
            $debt = $account ? model(Customer_collection::class)->account($saleId) : model(Customer_collection::class)->details($saleId, $opening);
            return $debt === null
                ? $this->response->setStatusCode(404)
                : $this->response->setBody($this->collectionView($debt, $opening, $requestKey, $draft, $message));
        };
        if ($channel === 'bank' && !$confirmed) {
            return $showError(400, 'Collections.confirm_required');
        }
        try {
            $collection = model(Customer_collection::class);
            $receiptId = $account
                ? $collection->recordAccount($saleId, $employee, $amount, $requestKey, $channel, $reference)
                : $collection->record($saleId, $employee, $amount, $requestKey, $opening, $channel, $reference);
            return redirect()->to(site_url('collections/receipt/' . $receiptId), 303);
        } catch (InvalidArgumentException $error) {
            return $showError(400, 'Collections.invalid');
        } catch (DomainException $error) {
            return match ($error->getMessage()) {
                'channel_disabled' => $showError(409, 'SalesCheckout.tender_unavailable'),
                'shift_required' => $showError(409, 'CashDrawers.error_shift_required'),
                'missing' => $this->response->setStatusCode(404),
                'balance' => $showError(409, 'Collections.balance_exceeded'),
                default => $showError(409, 'Collections.conflict'),
            };
        } catch (Throwable $error) {
            log_message('error', 'Customer collection could not complete for sale {saleId}.', ['saleId' => $saleId]);
            try {
                return $showError(503, 'Collections.retry_same');
            } catch (Throwable) {
                // Keep the original submitted form available via browser Back during an outage.
                return $this->response->setStatusCode(503)->setBody(lang('Collections.retry_same'));
            }
        }
    }

    public function getReceipt(int $receiptId): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if ($this->collector() === null) {
            return $this->response->setStatusCode(403);
        }
        $receipt = model(Customer_collection::class)->receipt($receiptId);
        $canOpenCustomer = $this->employee->has_grant('customers', $this->session->get('person_id'));
        if ($receipt === null) {
            return $this->response->setStatusCode(404);
        }
        $nativeReceipt = null;
        try {
            $nativeReceipt = ReceiptPrint::collection($receipt, config(OSPOS::class)->settings);
        } catch (Throwable $error) {
            log_message('error', 'Native collection receipt preparation failed for receipt {id}.', ['id' => $receiptId]);
        }
        return view('sales/collection_receipt', compact('receipt', 'canOpenCustomer', 'nativeReceipt'));
    }
}

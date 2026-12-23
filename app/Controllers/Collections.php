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
        $canAuditCorrection = $this->correctionActor() !== null;
        $canCorrect = $canAuditCorrection
            && empty($receipt['corrected_by']) && bccomp($receipt['amount'], '0', 2) > 0;
        return view('sales/collection_receipt', compact('receipt', 'canOpenCustomer', 'nativeReceipt', 'canCorrect', 'canAuditCorrection'));
    }

    private function correctionActor(): ?int
    {
        $id = $this->collector();
        return $id !== null && $this->employee->isAdmin($id) && $this->employee->has_grant('customers', $id) ? $id : null;
    }

    private function correctionPage(array $receipt, array $draft, ?array $plan = null, string $error = ''): string
    {
        $bankEnabled = SaleTenderPolicy::enabled(config(OSPOS::class)->settings, 'bank');
        $customer = model(Customer::class)->getInfo((int) $draft['target']);
        $targetName = trim($customer->first_name . ' ' . $customer->last_name);
        return view('sales/collection_correction', compact('receipt','draft','plan','error','bankEnabled','targetName'));
    }

    public function getCorrection(int $receiptId): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if ($this->correctionActor() === null) return $this->response->setStatusCode(403);
        $receipt = model(Customer_collection::class)->receipt($receiptId);
        if (!$receipt || (int)$receipt['receipt_id'] !== $receiptId) return $this->response->setStatusCode(404);
        if (!empty($receipt['corrected_by']) || bccomp($receipt['amount'],'0',2)<=0) return $this->response->setStatusCode(409);
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $key = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        $draft = ['mode'=>'correct','target'=>(string)$receipt['customer_id'],'amount'=>$receipt['amount'],
            'channel'=>$receipt['channel'],'reference'=>$receipt['reference_code'],'reason'=>'','key'=>$key];
        return $this->correctionPage($receipt, $draft);
    }

    public function postCorrection(int $receiptId): ResponseInterface
    {
        $this->response->setHeader('Cache-Control','private, no-store');
        $actor = $this->correctionActor();
        if ($actor === null) return $this->response->setStatusCode(403);
        $draft = [];
        foreach (['mode','target','amount','channel','reference','reason','key'] as $field) {
            $value = $this->request->getPost($field);
            if (!is_string($value)) return $this->response->setStatusCode(400);
            $draft[$field] = $value;
        }
        $receipt = model(Customer_collection::class)->receipt($receiptId);
        if (!$receipt || (int)$receipt['receipt_id'] !== $receiptId) return $this->response->setStatusCode(404);
        $confirm = $this->request->getPost('confirm') === '1';
        $preview = $this->request->getPost('preview');
        // Bind approval to the exact server-issued preview, the authenticated session
        // and request key. No client-supplied totals or drawer IDs are trusted.
        $sessionKey = 'collection_correction_preview_' . $receiptId;
        $saved = $this->session->get($sessionKey);
        if ($confirm && ($this->request->getPost('acknowledged') !== '1' || !is_string($preview) || !is_array($saved) || $saved['actor'] !== $actor
                || $saved['key'] !== $draft['key'] || $saved['expires'] < time()
                || !hash_equals($saved['preview'], $preview))) {
            return $this->response->setStatusCode(409)->setBody(lang('CollectionCorrections.stale'));
        }
        try {
            $result = model(Customer_collection::class)->correction($receiptId,$actor,$draft,$confirm ? $preview : null);
            if ($confirm) {
                return redirect()->to(site_url('collections/receipt/'.$result['receipt_id']),303);
            }
            $this->session->set($sessionKey,['actor'=>$actor,'key'=>$draft['key'],'preview'=>$result['preview'],'expires'=>time()+1200]);
            return $this->response->setBody($this->correctionPage($receipt,$draft,$result));
        } catch (InvalidArgumentException $error) {
            return $this->response->setStatusCode(400)->setBody($this->correctionPage($receipt,$draft,null,'invalid'));
        } catch (DomainException $error) {
            $kind = in_array($error->getMessage(),['missing','conflict','already_corrected','return_conflict','balance','stale','shift_required','insufficient','channel_disabled','forbidden','payout_reference'],true)
                ? $error->getMessage() : 'conflict';
            return $this->response->setStatusCode($kind === 'forbidden'?403:409)->setBody($this->correctionPage($receipt,$draft,null,$kind));
        } catch (Throwable $error) {
            log_message('error', 'Collection correction failed for receipt {id}: {type}', ['id'=>$receiptId,'type'=>get_class($error)]);
            return $this->response->setStatusCode(503)->setBody($this->correctionPage($receipt,$draft,null,'retry'));
        }
    }
}

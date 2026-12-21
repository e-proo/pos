<?php

namespace App\Controllers;

use App\Models\Customer;
use App\Models\Customer_collection;
use CodeIgniter\HTTP\ResponseInterface;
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

    public function getCollect(int $saleId): string|ResponseInterface
    {
        return $this->showCollection($saleId, false);
    }

    public function getOpening(int $openingId): string|ResponseInterface
    {
        return $this->showCollection($openingId, true);
    }

    private function showCollection(int $saleId, bool $opening): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if ($this->collector() === null) {
            return $this->response->setStatusCode(403);
        }
        $debt = model(Customer_collection::class)->details($saleId, $opening);
        if ($debt === null) {
            return $this->response->setStatusCode(404);
        }
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $requestKey = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        $customer = model(Customer::class)->getInfo((int) $debt['customer_id']);
        $customerName = trim($customer->first_name . ' ' . $customer->last_name);
        return view('sales/collection', compact('debt', 'requestKey', 'opening', 'customerName'));
    }

    public function postCollect(int $saleId): ResponseInterface
    {
        return $this->saveCollection($saleId, false);
    }

    public function postOpening(int $openingId): ResponseInterface
    {
        return $this->saveCollection($openingId, true);
    }

    private function saveCollection(int $saleId, bool $opening): ResponseInterface
    {
        $employee = $this->collector();
        if ($employee === null) {
            return $this->response->setStatusCode(403);
        }
        $amount = $this->request->getPost('amount');
        $requestKey = $this->request->getPost('request_key');
        if (!is_string($amount) || !is_string($requestKey)) {
            return $this->response->setStatusCode(400)->setBody(lang('Collections.invalid'));
        }
        try {
            $receiptId = model(Customer_collection::class)->record($saleId, $employee, $amount, $requestKey, $opening);
            return redirect()->to(site_url('collections/receipt/' . $receiptId), 303);
        } catch (InvalidArgumentException $error) {
            return $this->response->setStatusCode(400)->setBody(lang('Collections.invalid'));
        } catch (DomainException $error) {
            return match ($error->getMessage()) {
                'shift_required' => $this->response->setStatusCode(409)->setBody(lang('CashDrawers.error_shift_required')),
                'missing' => $this->response->setStatusCode(404),
                'balance' => $this->response->setStatusCode(409)->setBody(lang('Collections.balance_exceeded')),
                default => $this->response->setStatusCode(409)->setBody(lang('Collections.conflict')),
            };
        } catch (Throwable $error) {
            log_message('error', 'Customer collection could not complete for sale {saleId}.', ['saleId' => $saleId]);
            return $this->response->setStatusCode(503)->setBody(lang('Collections.retry_same'));
        }
    }

    public function getReceipt(int $receiptId): string|ResponseInterface
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        if ($this->collector() === null) {
            return $this->response->setStatusCode(403);
        }
        $receipt = model(Customer_collection::class)->receipt($receiptId);
        return $receipt === null ? $this->response->setStatusCode(404) : view('sales/collection_receipt', compact('receipt'));
    }
}

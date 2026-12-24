<?php

namespace App\Controllers;

use App\Libraries\SafeCsvUpload;

use App\Models\Customer;
use App\Models\Customer_opening_balance;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use InvalidArgumentException;
use Throwable;

class Opening_balances extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('customers');
    }

    private function owner(): ?int
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $id = (int)$this->session->get('person_id');
        return $id > 0 && $this->employee->isAdmin($id) && $this->employee->has_grant('reports_sales', $id) ? $id : null;
    }

    public function getIndex(): string|ResponseInterface
    {
        if ($this->owner() === null) {
            return $this->response->setStatusCode(403);
        }
        $customer = $this->request->getGet('customer');
        $customer = is_string($customer) && ctype_digit($customer) ? $customer : '';
        return view('customers/opening_balances', ['customer' => $customer, 'customerName' => $this->customerName($customer)]);
    }

    public function postPreview(): string|ResponseInterface
    {
        $actor = $this->owner();
        if ($actor === null) {
            return $this->response->setStatusCode(403);
        }
        $this->session->remove('opening_preview');
        try {
            $effectiveDate = $this->field('effective_date');
            $upload = $this->request->getFile('balances');
            $customer = $this->field('customer_id');
            $reference = $this->field('source_ref');
            $amount = $this->field('amount');
            $due = $this->field('due_date');
            if ($upload && $upload->getError() !== UPLOAD_ERR_NO_FILE) {
                if (implode('', [$customer, $reference, $amount, $due]) !== '' || !$upload->isValid() || strtolower($upload->getClientExtension()) !== 'csv'
                    || !SafeCsvUpload::validPath($upload->getTempName(), 131072)) {
                    throw new DomainException('csv');
                }
                $lines = $this->readCsv($upload->getTempName());
            } else {
                $lines = [1 => [$customer, $reference, $amount, $due]];
            }
            $preview = model(Customer_opening_balance::class)->preview($lines, $effectiveDate);
            $key = bin2hex(random_bytes(16));
            $this->session->set('opening_preview', ['actor' => $actor, 'key' => $key, 'expires' => time() + 1200, 'data' => $preview]);
            return view('customers/opening_balances', ['preview' => $preview, 'key' => $key]);
        } catch (DomainException $error) {
            $this->response->setStatusCode(422);
            return view('customers/opening_balances', [
                'error' => lang('OpeningBalances.' . $error->getMessage()),
                'line' => $error->getCode(),
                'customerName' => $this->customerName($customer ?? ''),
                'values' => [
                    'effective_date' => $effectiveDate ?? '',
                    'customer_id' => $customer ?? '',
                    'source_ref' => $reference ?? '',
                    'amount' => $amount ?? '',
                    'due_date' => $due ?? '',
                ],
            ]);
        } catch (InvalidArgumentException) {
            return $this->response->setStatusCode(422)->setBody(lang('OpeningBalances.date_or_size'));
        }
    }

    private function customerName(string $id): string
    {
        if (!ctype_digit($id) || strlen($id) > 10) {
            return '';
        }
        $customer = model(Customer::class)->getInfo((int) $id);
        return empty($customer->person_id) || (int) $customer->deleted === 1
            ? ''
            : trim($customer->first_name . ' ' . $customer->last_name);
    }

    private function field(string $name): string
    {
        $value = $this->request->getPost($name);
        if ($value === null) {
            return '';
        }
        if (!is_string($value) || strlen($value) > 1000) {
            throw new InvalidArgumentException();
        }
        return trim($value);
    }

    private function readCsv(string $path): array
    {
        $file = fopen($path, 'rb');
        if (!$file) {
            throw new DomainException('csv');
        }
        try {
            $header = fgetcsv($file, 0, ',', '"', '');
            if ($header) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0] ?? '');
            }
            if ($header !== ['customer_id', 'reference', 'amount', 'due_date']) {
                throw new DomainException('csv');
            }
            $data = [];
            $number = 1;
            while (($row = fgetcsv($file, 0, ',', '"', '')) !== false) {
                ++$number;
                if ($row === [null]) {
                    continue;
                }
                $data[$number] = $row;
                if (count($data) > 500) {
                    throw new DomainException('date_or_size');
                }
            }
            return $data;
        } finally {
            fclose($file);
        }
    }

    public function postApprove(): string|ResponseInterface
    {
        $actor = $this->owner();
        if ($actor === null) {
            return $this->response->setStatusCode(403);
        }
        $draft = $this->session->get('opening_preview');
        $key = $this->request->getPost('key');
        if (!$draft || !is_string($key) || !hash_equals($draft['key'], $key) || $draft['actor'] !== $actor
            || $draft['expires'] < time() || $this->request->getPost('confirmed') !== 'yes') {
            return $this->response->setStatusCode(409)->setBody(lang('OpeningBalances.expired'));
        }
        try {
            model(Customer_opening_balance::class)->approve($key, $actor, $draft['data']['rows']);
            return view('customers/opening_balances', ['approved' => $draft['data'], 'key' => $key]);
        } catch (DomainException) {
            return $this->response->setStatusCode(409)->setBody(lang('OpeningBalances.customer_or_ref'));
        } catch (Throwable $error) {
            log_message('error', 'Opening balance approval failed: {class}', ['class' => $error::class]);
            return $this->response->setStatusCode(503)->setBody(lang('Collections.retry_same'));
        }
    }
}

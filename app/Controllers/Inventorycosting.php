<?php

namespace App\Controllers;

use App\Models\Inventory_costing;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use Throwable;

class Inventorycosting extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('items');
    }

    public function getIndex(): ResponseInterface
    {
        if ($this->owner() === null) {
            return $this->response->setStatusCode(403);
        }

        $cost = model(Inventory_costing::class);
        $locations = $cost->locations();
        if ($locations === []) {
            return $this->response->setStatusCode(403);
        }
        $location = $this->request->getGet('location') ?? (string) array_key_first($locations);
        $from = $this->request->getGet('from') ?? date('Y-m-01');
        $through = $this->request->getGet('through') ?? date('Y-m-d');
        $page = filter_var($this->request->getGet('page') ?? '1', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20000]]);
        if (!is_string($location) || !preg_match('/\A[1-9][0-9]{0,9}\z/D', $location) || !isset($locations[(int) $location])) {
            return $this->response->setStatusCode(403);
        }
        if (!$this->validDay($from) || !$this->validDay($through) || $from > $through || $page === false) {
            return $this->response->setStatusCode(422)->setBody(lang('InventoryCosting.invalid'));
        }

        $location = (int) $location;
        return $this->response->setHeader('Cache-Control', 'no-store')->setBody(view('inventory/costing', [
            'locations' => $locations,
            'location' => $location,
            'from' => $from,
            'through' => $through,
            'page' => $page,
            'data' => $cost->periodReport($location, $from, $through, ($page - 1) * 50),
        ]));
    }

    public function postSettle(): ResponseInterface
    {
        return $this->write(false);
    }

    public function postReverse(): ResponseInterface
    {
        return $this->write(true);
    }

    private function write(bool $reverse): ResponseInterface
    {
        $employee = $this->owner();
        if ($employee === null) {
            return $this->response->setStatusCode(403);
        }
        $location = $this->request->getPost('location');
        $cost = model(Inventory_costing::class);
        if (!is_string($location) || !preg_match('/\A[1-9][0-9]{0,9}\z/D', $location) || !isset($cost->locations()[(int) $location])) {
            return $this->response->setStatusCode(403);
        }

        $id = $this->request->getPost($reverse ? 'entry_id' : 'deficit_id');
        $source = $this->request->getPost('invoice_line_id');
        $quantity = $this->request->getPost('quantity');
        $reason = $this->request->getPost('reason');
        $key = $this->request->getPost('request_key');
        if (!$this->validId($id) || !is_string($reason) || !is_string($key)
            || (!$reverse && (!$this->validId($source) || !is_string($quantity)))) {
            return $this->response->setStatusCode(422)->setBody(lang('InventoryCosting.invalid'));
        }
        try {
            $entryId = $reverse ? $cost->reverseAdjustment((int) $id, $employee, $reason, $key)
                : $cost->postAdjustment((int) $id, (int) $source, $quantity, $employee, $reason, $key);
            $url = site_url('inventorycosting') . '?' . http_build_query(['location' => $location]) . '#cost-entry-' . $entryId;

            return redirect()->to($url, 303);
        } catch (InvalidArgumentException) {
            return $this->response->setStatusCode(422)->setBody(lang('InventoryCosting.invalid'));
        } catch (DomainException $e) {
            $code = match ($e->getMessage()) {
                'missing' => 404,
                'forbidden' => 403,
                default => 409,
            };
            $reason = match ($e->getMessage()) {
                'closed_period' => 'closed_period',
                'review_needed' => 'review_needed',
                'quantity_limit' => 'quantity_limit',
                'match' => 'match',
                default => 'conflict',
            };
            return $this->response->setStatusCode($code)->setBody(lang('InventoryCosting.' . $reason));
        } catch (Throwable $e) {
            log_message('error', 'Inventory costing transaction failed: {class}', ['class' => $e::class]);
            return $this->response->setStatusCode(503)->setBody(lang('InventoryCosting.retry'));
        }
    }

    private function owner(): ?int
    {
        $id = (int) $this->session->get('person_id');
        return $id > 0 && $this->employee->isAdmin($id) ? $id : null;
    }

    private function validId(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,17}\z/D', $value) === 1;
    }

    private function validDay(mixed $value): bool
    {
        if (!is_string($value) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $value)) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}

<?php

namespace App\Controllers;

use App\Models\Inventory_deficit;
use App\Libraries\GridDocument;
use CodeIgniter\HTTP\ResponseInterface;

/** Read-only inventory history and manager follow-up actions for the Items controller. */
trait InventoryDeficitEndpoints
{
    public function getInventoryDeficitPeriods(): ResponseInterface
    {
        $manager = $this->canManageDeficits();
        $scope = $this->request->getGet('scope') ?? 'active';
        if (!in_array($scope, ['active', 'closed', 'alerts'], true)) {
            return $this->response->setStatusCode(422);
        }
        if ($scope === 'alerts' && !$manager) {
            return $this->response->setStatusCode(403);
        }
        $allowed = $this->stock_location->get_allowed_locations('items');
        $location = $this->request->getGet('location');
        if ($location !== null && $location !== '') {
            $location = $this->deficitInteger($location, 1);
            if ($location === null || !array_key_exists($location, $allowed)) {
                return $this->response->setStatusCode(403);
            }
        } else {
            $location = null;
        }
        $page = $this->negativeStockPage();
        $native=GridDocument::requested();
        $rows = model(Inventory_deficit::class)->listPeriods(
            $location === null ? array_keys($allowed) : [$location],
            $scope,
            $native?0:($page-1)*50,
            $native?GridDocument::LIMIT+1:51
        );
        if($native){
            $headings=array_map('lang',['Items.name','Items.item_number','Items.stock_location','InventoryDeficit.started','InventoryDeficit.age_minutes','InventoryDeficit.ended','Items.current_quantity']);
            if($manager)$headings[]=lang('InventoryDeficit.alerts');
            $payload=array_map(static function(array $row)use($manager){
                $line=[$row['name'],$row['item_number'],$row['location_name'],$row['started_at']??lang('InventoryDeficit.unknown_start'),
                    $row['age_minutes']??'—',$row['closed_at']??'—',($row['quantity']??'—').' '.($row['pack_name']?:lang('Items.default_pack_name'))];
                if($manager)$line[]=(int)$row['pending_stage']>0?lang((int)$row['pending_stage']===2?'InventoryDeficit.escalated':'InventoryDeficit.due'):'—';
                return $line;
            },$rows);
            return GridDocument::respond($this->response,lang('InventoryDeficit.periods'),$headings,$payload,[4],
                lang('InventoryDeficit.'.$scope).' · '.($location===null?lang('NegativeStock.all_locations'):(string)$allowed[$location]));
        }

        return $this->response->setHeader('Cache-Control', 'no-store')->setBody(view('items/inventory_deficit_periods', [
            'locations' => $allowed, 'location' => $location, 'page' => $page,
            'hasNext' => count($rows) > 50, 'rows' => array_slice($rows, 0, 50),
            'scope' => $scope, 'manager' => $manager,
            'admin' => $this->employee->isAdmin((int) $this->session->get('person_id')),
        ]));
    }

    public function getInventoryDeficitPeriod(int $id): ResponseInterface
    {
        $model = model(Inventory_deficit::class);
        $period = $model->getPeriod($id, $this->deficitLocationIds());
        if ($period === null) {
            return $this->response->setStatusCode(404);
        }
        $manager = $this->canManageDeficits();
        $page = $this->negativeStockPage();
        $notes = $manager ? $model->notes($id, ($page - 1) * 50, 51) : [];

        return $this->response->setHeader('Cache-Control', 'no-store')->setBody(view('items/inventory_deficit_period', [
            'period' => $period, 'manager' => $manager, 'page' => $page,
            'notes' => array_slice($notes, 0, 50), 'hasNext' => count($notes) > 50,
            'acks' => $manager ? $model->acknowledgements($id) : [],
            'movements' => $model->latestMovements((int) $period['item_id'], (int) $period['location_id']),
        ]));
    }

    public function postInventoryDeficitNote(int $id): ResponseInterface
    {
        if (!$this->canManageDeficits()) {
            return $this->response->setStatusCode(403);
        }
        $model = model(Inventory_deficit::class);
        $locations = $this->deficitLocationIds();
        if ($model->getPeriod($id, $locations) === null) {
            return $this->response->setStatusCode(404);
        }
        $reason = $this->request->getPost('reason');
        $note = $this->request->getPost('note');
        if (!is_string($reason) || !is_string($note) || trim($reason) === ''
            || mb_strlen(trim($reason)) > 120 || mb_strlen(trim($note)) > 1000) {
            return $this->response->setStatusCode(422)->setBody(lang('InventoryDeficit.invalid_note'));
        }
        if (!$model->addNote($id, $locations, (int) $this->session->get('person_id'), trim($reason), trim($note))) {
            return $this->response->setStatusCode(500);
        }

        return redirect()->to(site_url('items/inventoryDeficitPeriod/' . $id), 303);
    }

    public function postInventoryDeficitAck(int $id): ResponseInterface
    {
        if (!$this->canManageDeficits()) {
            return $this->response->setStatusCode(403);
        }
        $stage = $this->deficitInteger($this->request->getPost('stage'), 1, 2);
        if ($stage === null) {
            return $this->response->setStatusCode(422)->setBody(lang('InventoryDeficit.invalid_alert'));
        }
        $result = model(Inventory_deficit::class)->acknowledge(
            $id, $this->deficitLocationIds(), (int) $this->session->get('person_id'), $stage
        );

        return match ($result) {
            'saved' => redirect()->to(site_url('items/inventoryDeficitPeriods') . '?scope=alerts', 303),
            'missing' => $this->response->setStatusCode(404),
            'stale' => $this->response->setStatusCode(409)->setBody(lang('InventoryDeficit.stale_alert')),
            default => $this->response->setStatusCode(500),
        };
    }

    public function getInventoryDeficitSettings(): ResponseInterface
    {
        if (!$this->employee->isAdmin((int) $this->session->get('person_id'))) {
            return $this->response->setStatusCode(403);
        }
        $model = model(Inventory_deficit::class);

        return $this->response->setHeader('Cache-Control', 'no-store')->setBody(view('items/inventory_deficit_settings', [
            'settings' => $model->settings(), 'audit' => $model->recentSettingsChanges(),
        ]));
    }

    public function postInventoryDeficitSettings(): ResponseInterface
    {
        $actor = (int) $this->session->get('person_id');
        if (!$this->employee->isAdmin($actor)) {
            return $this->response->setStatusCode(403);
        }
        $due = $this->deficitInteger($this->request->getPost('due_minutes'), 0, Inventory_deficit::MAX_MINUTES);
        $escalation = $this->deficitInteger($this->request->getPost('escalation_minutes'), 0, Inventory_deficit::MAX_MINUTES);
        $revision = $this->deficitInteger($this->request->getPost('revision'), 0);
        if ($due === null || $escalation === null || $revision === null) {
            return $this->response->setStatusCode(422)->setBody(lang('InventoryDeficit.invalid_settings'));
        }
        $result = model(Inventory_deficit::class)->saveSettings($due, $escalation, $revision, $actor);

        return match ($result) {
            'saved' => redirect()->to(site_url('items/inventoryDeficitSettings'), 303),
            'invalid' => $this->response->setStatusCode(422)->setBody(lang('InventoryDeficit.invalid_settings')),
            'stale' => $this->response->setStatusCode(409)->setBody(lang('InventoryDeficit.stale_settings')),
            default => $this->response->setStatusCode(500),
        };
    }

    private function canManageDeficits(): bool
    {
        return $this->employee->has_grant('reports_inventory', (int) $this->session->get('person_id'));
    }

    private function deficitLocationIds(): array
    {
        return array_keys($this->stock_location->get_allowed_locations('items'));
    }

    private function deficitInteger(mixed $value, int $min, int $max = 2147483647): ?int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);

        return $number === false ? null : $number;
    }
}

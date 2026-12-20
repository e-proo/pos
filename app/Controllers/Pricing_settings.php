<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\FxRetail;
use CodeIgniter\HTTP\ResponseInterface;
use DomainException;
use InvalidArgumentException;

final class Pricing_settings extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('receivings', null, 'office');
    }

    public function getIndex(): string|ResponseInterface
    {
        if (!$this->allowed()) {
            return $this->response->setStatusCode(403);
        }
        return $this->page();
    }

    public function postUpdateSettings(): string|ResponseInterface
    {
        if (!$this->allowed()) {
            return $this->response->setStatusCode(403);
        }

        $step = $this->request->getPost('step');
        $state = $this->request->getPost('enabled');
        if (!in_array($step, ['10', '100'], true) || !in_array($state, ['0', '1'], true)) {
            $this->response->setStatusCode(422);
            return $this->page('invalid');
        }

        try {
            model(FxRetail::class)->configure((int)$step, $state === '1');
        } catch (InvalidArgumentException|DomainException $error) {
            $this->response->setStatusCode($error instanceof DomainException ? 409 : 422);
            return $this->page($error->getMessage());
        }
        $this->session->setFlashdata('pricing_settings_saved', true);
        return redirect()->to(site_url('office/pricing-settings'))->setStatusCode(303);
    }

    private function allowed(): bool
    {
        $person = (int)$this->session->get('person_id');
        return $this->employee->isAdmin($person) && $this->employee->has_module_grant('office', $person);
    }

    private function page(?string $error = null): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        return view('home/pricing_settings', [
            'settings' => model(FxRetail::class)->settings(),
            'saved' => $this->session->getFlashdata('pricing_settings_saved'),
            'error' => $error,
        ]);
    }
}

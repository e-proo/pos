<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Libraries\SaleTenderPolicy;
use App\Models\Appconfig;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;

final class Sale_payment_settings extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('office', null, 'office');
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

        $bank = $this->request->getPost('bank');
        $check = $this->request->getPost('check');
        if (!in_array($bank, ['0', '1'], true) || !in_array($check, ['0', '1'], true)) {
            $this->response->setStatusCode(422);
            return $this->page('tender_invalid');
        }

        if (!model(Appconfig::class)->batch_save([
            SaleTenderPolicy::BANK_KEY => $bank,
            SaleTenderPolicy::CHECK_KEY => $check,
        ])) {
            $this->response->setStatusCode(500);
            return $this->page('tender_save_failed');
        }

        $this->session->setFlashdata('sale_payment_settings_saved', true);
        return redirect()->to(site_url('office/payment-methods'))->setStatusCode(303);
    }

    private function allowed(): bool
    {
        return $this->employee->isAdmin((int)$this->session->get('person_id'));
    }

    private function page(?string $error = null): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $config = config(OSPOS::class)->settings;
        return view('home/payment_methods', [
            'bankEnabled' => SaleTenderPolicy::enabled($config, 'bank'),
            'checkEnabled' => SaleTenderPolicy::enabled($config, 'check'),
            'saved' => $this->session->getFlashdata('sale_payment_settings_saved'),
            'error' => $error,
        ]);
    }
}

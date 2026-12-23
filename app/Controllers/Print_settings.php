<?php

namespace App\Controllers;

use App\Libraries\PrintFontPolicy;
use App\Models\Appconfig;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;

final class Print_settings extends Secure_Controller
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
        $font = $this->request->getPost('print_font');
        if (!PrintFontPolicy::valid($font)) {
            $this->response->setStatusCode(422);
            return $this->page('invalid');
        }
        if (!model(Appconfig::class)->batch_save([PrintFontPolicy::KEY => $font])) {
            $this->response->setStatusCode(500);
            return $this->page('save_failed');
        }
        $this->session->setFlashdata('print_settings_saved', true);
        return redirect()->to(site_url('office/print-settings'))->setStatusCode(303);
    }

    private function allowed(): bool
    {
        return $this->employee->isAdmin((int) $this->session->get('person_id'));
    }

    private function page(?string $error = null): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        return view('home/print_settings', [
            'selected' => PrintFontPolicy::selected(config(OSPOS::class)->settings),
            'error' => $error,
            'saved' => $this->session->getFlashdata('print_settings_saved'),
        ]);
    }
}

<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\PurchaseFxRate;
use App\Libraries\GridDocument;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;

class Purchase_fx extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('receivings');
    }

    public function getIndex(): string|ResponseInterface
    {
        if (!$this->mayManage()) {
            return $this->response->setStatusCode(403);
        }

        if(GridDocument::requested()){
            $t=static fn($key)=>lang('PurchaseFx.'.$key);
            $rows=model(PurchaseFxRate::class)->listRecent(GridDocument::LIMIT+1);
            $zone=(new DateTimeImmutable())->getTimezone();
            $payload=array_map(static fn($r)=>[$r['rate_id'],$r['currency_code'],$r['yer_per_unit'].' YER',
                (new DateTimeImmutable($r['effective_at'],new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d H:i'),$r['source_reference']],$rows);
            return GridDocument::respond($this->response,$t('history'),[lang('Common.id'),$t('currency'),$t('rate'),lang('ReceivingUi.effective'),$t('source')],$payload,[2]);
        }
        return $this->page();
    }

    public function postRecord(): string|ResponseInterface
    {
        if (!$this->mayManage()) {
            return $this->response->setStatusCode(403);
        }

        $currency = $this->request->getPost('currency');
        $rate = $this->request->getPost('rate');
        $time = $this->request->getPost('effective_at');
        $reference = $this->request->getPost('source_reference');
        $key = $this->request->getPost('request_key');
        $input = ['currency' => $currency, 'rate' => $rate, 'effective_at' => $time, 'source_reference' => $reference, 'request_key' => $key];
        $effective = is_string($time) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $time) : false;
        if (!is_string($currency) || !is_string($rate) || !is_string($reference) || !is_string($key)
            || $effective === false || $effective->format('Y-m-d\TH:i') !== $time) {
            $this->response->setStatusCode(422);

            return $this->page('invalid', $input);
        }

        // Accept Arabic digit and decimal input without changing the canonical persisted representation.
        $rate = strtr(trim($rate), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.',
        ]);
        try {
            model(PurchaseFxRate::class)->recordManual($currency, $rate, $effective, $reference, (int) $this->session->get('person_id'), $key);
        } catch (InvalidArgumentException) {
            $this->response->setStatusCode(422);

            return $this->page('invalid', $input);
        } catch (DomainException) {
            $this->response->setStatusCode(409);

            return $this->page('conflict', array_diff_key($input, ['request_key' => true]));
        }

        $this->session->setFlashdata('purchase_fx_saved', $currency);

        return redirect()->to(site_url('purchase-fx'))->setStatusCode(303);
    }

    private function mayManage(): bool
    {
        $id = (int) $this->session->get('person_id');

        return $this->employee->isAdmin($id) || $this->employee->has_grant(PurchaseFxRate::PERMISSION, $id);
    }

    private function page(?string $error = null, array $input = []): string
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        $ledger = model(PurchaseFxRate::class);
        $now = new DateTimeImmutable();
        $current = [];
        foreach (['SAR', 'USD'] as $currency) {
            try {
                $current[$currency] = $ledger->snapshot($currency, $now, $now);
            } catch (DomainException) {
                $current[$currency] = null;
            }
        }
        $input = array_filter($input, 'is_string');

        return view('receivings/purchase_fx', [
            'error' => $error,
            'saved' => $this->session->getFlashdata('purchase_fx_saved'),
            'canReviewPricing' => $this->employee->isAdmin((int) $this->session->get('person_id')),
            'input' => $input + [
                'currency' => 'SAR', 'rate' => '', 'effective_at' => $now->format('Y-m-d\TH:i'),
                'source_reference' => '', 'request_key' => bin2hex(random_bytes(24)),
            ],
            'current' => $current,
            'recent' => $ledger->listRecent(30),
            'timezone' => $now->getTimezone()->getName(),
        ]);
    }
}

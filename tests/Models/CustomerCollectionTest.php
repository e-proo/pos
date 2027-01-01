<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Customer_collection;
use App\Models\Customer_opening_balance;
use App\Models\Customer_receivable;
use App\Models\Sale;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use DomainException;
use Tests\Support\DatabaseBootstrapTrait;

final class CustomerCollectionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $seedOnce = true;
    protected $refresh = false;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();
        parent::setUp();
        config(OSPOS::class)->update_settings();
        helper(['locale']);
    }

    public function testTwoReceiptsSettleDebtWithoutCountingANewSale(): void
    {
        $this->db->table('people')->insert([
            'first_name' => 'POS4', 'last_name' => 'Fixture', 'phone_number' => '',
            'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '',
            'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $customer = (int)$this->db->insertID();
        $this->db->table('customers')->insert(['person_id' => $customer, 'employee_id' => 1]);
        $oldDate = '2020-01-01 13:00:00';
        $this->db->table('sales')->insert([
            'sale_time' => $oldDate, 'customer_id' => $customer, 'employee_id' => 1,
            'comment' => '', 'sale_status' => COMPLETED, 'sale_type' => SALE_TYPE_POS,
        ]);
        $sale = (int)$this->db->insertID();
        $this->db->table('customer_receivables')->insert([
            'sale_id' => $sale, 'customer_id' => $customer, 'employee_id' => 1,
            'original_due' => '600.00', 'opened_at' => $oldDate,
        ]);

        $m = new Customer_collection($this->db);
        $key = '11111111-1111-4111-8111-111111111111';
        $first = $m->record($sale, 1, '250.00', $key);
        self::assertSame($first, $m->record($sale, 1, '250', $key));
        self::assertSame('350.00', $m->details($sale)['balance']);
        try {
            $m->record($sale, 1, '350.01', '33333333-3333-4333-8333-333333333333');
            self::fail('An excessive payment was accepted');
        } catch (DomainException $error) {
            self::assertSame('balance', $error->getMessage());
        }
        $second = $m->record($sale, 1, '350', '22222222-2222-4222-8222-222222222222');
        self::assertNotSame($first, $second);
        self::assertSame('0.00', $m->details($sale)['balance']);
        self::assertSame($customer, (int)$m->receipt($second)['customer_id']);
        self::assertSame(date('Y-m-d'), substr($m->receipt($first)['received_at'], 0, 10));
        self::assertSame(2, $this->db->table('sales_payments')->where('sale_id', $sale)->countAllResults());
        self::assertSame(1, $this->db->table('sales')->where('customer_id', $customer)->countAllResults());
        self::assertSame($oldDate, $this->db->table('sales')->where('sale_id', $sale)->get()->getRowArray()['sale_time']);

        $filters = array_fill_keys(['only_cash', 'only_due', 'only_check', 'only_creditcard',
            'only_debit', 'only_bank_transfer', 'only_wallet', 'only_invoices', 'is_valid_receipt', 'selected_customer'], false);
        $filters['sale_type'] = 'all';
        $today = date('Y-m-d');
        $sales = new Sale($this->db);
        $usesTime = !empty(config(OSPOS::class)->settings['date_or_time_format']);
        $start = $usesTime ? ' 00:00:00' : '';
        $end = $usesTime ? ' 23:59:59' : '';
        $current = $sales->getPaymentsSummary('POS4', $filters + ['start_date' => $today . $start, 'end_date' => $today . $end]);
        $sum = array_sum(array_column($current, 'payment_amount'));
        self::assertSame(600.0, (float)$sum);
        self::assertEmpty($sales->getPaymentsSummary('POS4', $filters + ['start_date' => '2020-01-01' . $start, 'end_date' => '2020-01-01' . $end]));
    }

    public function testAccountUsesOpeningTimeAndRollsBackPartialWrites(): void
    {
        $this->db->table('people')->insert([
            'first_name' => 'FIFO42', 'last_name' => 'Fixture', 'phone_number' => '',
            'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '',
            'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $customer = (int) $this->db->insertID();
        $this->db->table('customers')->insert(['person_id' => $customer, 'employee_id' => 1]);
        $ids = [];
        foreach (['2020-01-02 12:00:00', '2020-01-01 12:00:00'] as $time) {
            $this->db->table('sales')->insert([
                'sale_time' => $time, 'customer_id' => $customer, 'employee_id' => 1,
                'comment' => '', 'sale_status' => COMPLETED, 'sale_type' => SALE_TYPE_POS,
            ]);
            $ids[] = $sale = (int) $this->db->insertID();
            $this->db->table('customer_receivables')->insert([
                'sale_id' => $sale, 'customer_id' => $customer, 'employee_id' => 1,
                'original_due' => '100.00', 'opened_at' => $time,
            ]);
        }
        [$later, $earlier] = $ids;
        $key = '12345678-1234-4123-8123-123456789012';
        $model = new Customer_collection($this->db);
        $this->db->table('sales')->where('sale_id', $later)->update(['sale_status' => SUSPENDED]);
        try {
            $model->recordAccount($customer, 1, '125.75', $key, 'cash', '');
            self::fail('Second debt must be eligible');
        } catch (DomainException $error) {
            self::assertSame('conflict', $error->getMessage());
        }
        self::assertSame('100.00', $model->details($earlier)['balance']);
        self::assertSame(0, $this->db->table('sales_payments')->whereIn('sale_id', $ids)->countAllResults());
        $this->db->table('sales')->where('sale_id', $later)->update(['sale_status' => COMPLETED]);
        $receipt = $model->recordAccount($customer, 1, '125.75', $key, 'cash', '');
        self::assertSame('0.00', $model->details($earlier)['balance']);
        self::assertSame('74.25', $model->details($later)['balance']);
        self::assertCount(2, $model->receipt($receipt)['allocations']);
        $filters = array_fill_keys(['only_cash', 'only_due', 'only_check', 'only_creditcard',
            'only_debit', 'only_bank_transfer', 'only_wallet', 'only_invoices', 'is_valid_receipt', 'selected_customer'], false);
        $today = date('Y-m-d');
        $time = !empty(config(OSPOS::class)->settings['date_or_time_format']);
        $result = (new Sale($this->db))->getPaymentsSummary('FIFO42', $filters + [
            'sale_type' => 'all', 'start_date' => $today . ($time ? ' 00:00:00' : ''),
            'end_date' => $today . ($time ? ' 23:59:59' : ''),
        ]);
        self::assertSame(1, (int) $result[0]['count']);
        self::assertSame(125.75, (float) $result[0]['payment_amount']);
    }
    public function testOpeningDebtPreviewNormalizesExactAmountAndApprovalIsIdempotent(): void
    {
        $this->db->table('people')->insert([
            'first_name' => 'Opening debt', 'last_name' => 'Fixture', 'phone_number' => '',
            'email' => '', 'address_1' => '', 'address_2' => '', 'city' => '',
            'state' => '', 'zip' => '', 'country' => '', 'comments' => '',
        ]);
        $id = (int) $this->db->insertID();
        $this->db->table('customers')->insert(['person_id' => $id, 'employee_id' => 1]);
        $count = fn (): int => $this->db->table('customer_opening_balances')->where('customer_id', $id)->countAllResults();
        $snapshot = fn (): array => array_map(fn ($table): int => $this->db->table($table)->countAllResults(),
            ['sales', 'sales_payments', 'inventory', 'pos_cash_movements']);
        $before = $snapshot();
        $model = new Customer_opening_balance($this->db);
        $today = date('Y-m-d');
        $row = [(string) $id, 'OPENING', '٥٠٬٠٠٠', ''];
        foreach (['0', '-50', '5,0', '50,00', '1e3'] as $invalid) {
            try {
                $model->preview([[(string) $id, 'OPENING', $invalid, '']], $today);
                self::fail('Invalid opening amount accepted');
            } catch (DomainException $error) {
                self::assertSame('invalid_amount', $error->getMessage());
            }
        }
        $preview = $model->preview([$row], $today);
        self::assertSame('50000.00', $preview['total']);
        self::assertSame(0, $count());
        $key = bin2hex(random_bytes(16));
        $model->approve($key, 1, $preview['rows']);
        $model->approve($key, 1, $preview['rows']);
        self::assertSame(1, $count());
        self::assertSame('50000.00', (new Customer_receivable($this->db))->statement($id)['outstanding']);
        try {
            $model->preview([$row], $today);
            self::fail('Duplicate opening reference accepted');
        } catch (DomainException $error) {
            self::assertSame('duplicate_reference', $error->getMessage());
        }
        self::assertSame($before, $snapshot());
    }

}

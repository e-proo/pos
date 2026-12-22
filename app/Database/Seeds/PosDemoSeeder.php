<?php

declare(strict_types=1);

namespace App\Database\Seeds;

use App\Libraries\CollectionFollowupInput;
use App\Libraries\PurchaseInvoiceInput;
use App\Models\Appconfig;
use App\Models\Cashup;
use App\Models\Customer;
use App\Models\Customer_collection;
use App\Models\Customer_collection_followup;
use App\Models\Customer_opening_balance;
use App\Models\Employee;
use App\Models\FxRetail;
use App\Models\Inventory_policy_change;
use App\Models\InventoryScopedPolicy;
use App\Models\Item;
use App\Models\PurchaseCurrencyInvoice;
use App\Models\PurchaseFxRate;
use App\Models\Receiving;
use App\Models\Sale;
use App\Models\Stock_location;
use App\Models\Supplier;
use App\Models\SupplierPayable;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Seeder;
use Config\Database;
use Config\OSPOS;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

final class PosDemoSeeder extends Seeder
{
    private const SCHEMA  = 'ospos_demo';
    private const VERSION = 'pos-demo-v1';
    private const MARKER  = 'pos_demo_seed_version';

    public static function usesExistingDatabase(): bool
    {
        return getenv('POS_DEMO_SEED') === 'existing';
    }

    private static function targetSchema(): string
    {
        if (!self::usesExistingDatabase()) {
            return self::SCHEMA;
        }

        $schema = getenv('POS_DEMO_DATABASE');
        if (!is_string($schema) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $schema)) {
            throw new RuntimeException('Set POS_DEMO_DATABASE to the exact name of your local development database.');
        }

        return $schema;
    }

    public static function assertConfigured(): void
    {
        $config     = config(Database::class);
        $connection = $config->development;
        if (!is_cli() || ENVIRONMENT !== 'development' || !in_array(getenv('POS_DEMO_SEED'), ['1', 'existing'], true)
                      || $config->defaultGroup !== 'development'
                      || ($connection['database'] ?? '') !== self::targetSchema()
                      || ($connection['DBDriver'] ?? '') !== 'MySQLi'
                      || !in_array($connection['hostname'] ?? '', ['127.0.0.1', 'localhost', '::1'], true)
                      || !empty($connection['DSN']) || !empty($connection['failover'])) {
            throw new RuntimeException('Demo seed refused: require a local MySQLi development connection and a matching explicit database target.');
        }
    }

    public static function assertConnection(BaseConnection $db): void
    {
        self::assertConfigured();
        $target = self::targetSchema();
        if (!in_array($db->hostname, ['127.0.0.1', 'localhost', '::1'], true)
            || $db->getDatabase() !== $target
            || $db->query('SELECT DATABASE() AS name')->getRow('name') !== $target) {
            throw new RuntimeException('Demo seed refused. The active connection does not match the local database target.');
        }
    }

    public function run(): void
    {
        self::assertConnection($this->db);
        $existing = self::usesExistingDatabase();
        $lock = 'pos_demo:' . substr(hash('sha256', self::targetSchema()), 0, 48);
        $this->require(
            (int) $this->db->query('SELECT GET_LOCK(?, 0) AS locked', [$lock])->getRow('locked') === 1,
            'Another demo seed is already running.',
        );
        $originalTimezone = date_default_timezone_get();

        try {
            foreach (['app_config', 'purchase_supplier_payments', 'fx_retail_settings', 'inventory_scoped_policy'] as $table) {
                $this->require($this->db->tableExists($table), 'Database is not ready; run php spark migrate -n App first.');
            }
            if ($this->db->table('app_config')->where('key', self::MARKER)->countAllResults() !== 0) {
                CLI::write('Demo data already installed. No changes made.', 'yellow');

                return;
            }
            $actor = $existing ? $this->existingAdmin() : $this->freshAdmin();
            $password = $existing ? null : 'Demo-' . bin2hex(random_bytes(10));
            $this->require($this->db->transBegin(), 'Unable to start demo transaction.');

            try {
                $identity = model(Employee::class)->getInfo($actor);
                session()->set([
                    'person_id' => $actor,
                    Employee::SESSION_PROOF => Employee::sessionProof($actor, $identity->password)
                ]);
                $stock = model(Stock_location::class);
                $location = $stock->getDefaultLocationId('sales');
                $this->require($location !== null && $stock->is_allowed_location($location, 'receivings'),
                    'No permitted stock location for sales and receiving.');
                if ($existing) {
                    $this->checkFixtureIdentifiers();
                }
                $this->seed($actor, $location, $password === null ? null : password_hash($password, PASSWORD_DEFAULT));
                $this->require($this->db->transStatus() && $this->db->transCommit(), 'Unable to commit demo data.');
            } catch (Throwable $error) {
                $this->db->transRollback();
                cache()->delete('settings');

                throw $error;
            } finally {
                session()->remove('person_id');
            }
        } finally {
            date_default_timezone_set($originalTimezone);
            $this->db->query('SELECT RELEASE_LOCK(?)', [$lock]);
        }

        CLI::write('Demo data installed in ' . self::targetSchema() . '.', 'green');
        if ($password !== null) {
            CLI::write('Username: admin');
            CLI::write('Demo password: ' . $password);
        } else {
            CLI::write('Use your existing login. Shop settings and cash drawers were not changed.');
        }
    }

    private function freshAdmin(): int
    {
        foreach (['items', 'inventory', 'item_quantities', 'sales', 'receivings', 'customers', 'suppliers',
            'cash_up', 'expenses', 'giftcards', 'purchase_fx_rates', 'purchase_currency_invoices',
            'customer_opening_balances', 'customer_collection_followups', 'quick_receipts'] as $table) {
            $this->require($this->db->table($table)->countAllResults() === 0, 'Refusing a non-empty database: ' . $table);
        }
        $users = $this->db->table('employees')->get()->getResultArray();
        $this->require(
            count($users) === 1 && $users[0]['username'] === 'admin' && (int) $users[0]['deleted'] === 0
            && (int) $users[0]['person_id'] === 1 && password_verify('pointofsale', $users[0]['password'])
            && $this->db->table('people')->countAllResults() === 1,
            'Expected only the unchanged initial administrator on a fresh demo database.',
        );

        return 1;
    }

    private function existingAdmin(): int
    {
        $model = model(Employee::class);
        $employees = $this->db->table('employees')->select('person_id')
            ->where('deleted', 0)->orderBy('person_id')->get()->getResultArray();
        foreach ($employees as $employee) {
            $id = (int) $employee['person_id'];
            if ($model->isAdmin($id)) {
                return $id;
            }
        }

        throw new RuntimeException('No active administrator found. Create an administrator before seeding.');
    }

    private function checkFixtureIdentifiers(): void
    {
        $barcodes = array_map(fn (int $number): string => $this->barcode($number), range(1, 8));
        foreach ([
            ['items', 'item_number', $barcodes],
            ['customers', 'account_number', ['DEMO-C1', 'DEMO-C2', 'DEMO-C3']],
            ['suppliers', 'account_number', ['DEMO-SAR', 'DEMO-USD', 'DEMO-YER']],
            ['sales', 'invoice_number', ['DEMO-CREDIT-600']],
            ['purchase_currency_invoices', 'invoice_reference',
                ['DEMO-SAR-100', 'DEMO-USD-20', 'DEMO-YER-STOCK', 'DEMO-COVER-5']],
        ] as [$table, $column, $values]) {
            $this->require($this->db->table($table)->whereIn($column, $values)->countAllResults() === 0,
                'Demo identifiers already in use in ' . $table . '; no rows were overwritten.');
        }
    }

    private function seed(int $actor, int $location, ?string $passwordHash): void
    {
        $app = model(Appconfig::class);
        $existing = $passwordHash === null;
        if (!$existing) {
            $this->require($app->batch_save([
                'company'           => 'بقالة التجربة',
                'address'           => 'عدن - موقع افتراضي',
                'language'          => 'arabic',
                'language_code'     => 'ar-EG',
                'number_locale'     => 'en_US',
                'currency_symbol'   => 'ر.ي',
                'currency_code'     => 'YER',
                'timezone'          => 'Asia/Aden',
                'dateformat'        => 'Y-m-d',
                'timeformat'        => 'H:i:s',
                'currency_decimals' => '0',
                'cash_decimals'     => '0',
                'quantity_decimals' => '0',
                'invoice_enable'    => '1',
                'country_codes'     => 'YE',
            ]), 'Unable to configure the demo shop.');
            $this->require(model(Employee::class)->change_password([
                'password' => $passwordHash, 'hash_version' => 2,
            ], $actor), 'Unable to replace the initial administrator password.');
            session()->set(Employee::SESSION_PROOF, Employee::sessionProof($actor, $passwordHash));
        }

        $settings = config(OSPOS::class);
        $settings->update_settings();
        $timezone = (string) ($settings->settings['timezone'] ?? 'Asia/Aden');
        date_default_timezone_set($timezone);
        service('language')->setLocale((string) ($settings->settings['language_code'] ?? 'en'));

        $now       = new DateTimeImmutable('now', new DateTimeZone($timezone));
        $today     = $now->format('Y-m-d');
        $yesterday = $now->modify('-1 day')->setTime(12, 0);
        $overdue   = $now->modify('-2 days')->format('Y-m-d');
        $soon      = $now->modify('+7 days')->format('Y-m-d');

        $milk    = $this->item(1, 'حليب مستورد', 'ألبان', '200', '150');
        $rice    = $this->item(2, 'أرز يمني 1 كجم', 'مواد غذائية', '600', '450');
        $oil     = $this->item(3, 'زيت طبخ مستورد', 'مواد غذائية', '1800', '1300');
        $water   = $this->item(4, 'مياه صغيرة', 'مشروبات', '150', '100');
        $biscuit = $this->item(5, 'بسكويت شوكولاتة', 'وجبات خفيفة', '250', '160');
        $tea     = $this->item(6, 'شاي أسود', 'مشروبات', '450', '300');
        $open    = $this->item(7, 'لبن - عجز مفتوح', 'ألبان', '300', '220');
        $covered = $this->item(8, 'عصير - عجز مغطّى', 'مشروبات', '350', '240');

        $credit  = $this->customer('أحمد', 'مثال', 'DEMO-C1');
        $opening = $this->customer('ليلى', 'مثال', 'DEMO-C2');
        $this->customer('سالم', 'مثال', 'DEMO-C3');
        $saudi  = $this->supplier('مورد الألبان التجريبي', 'DEMO-SAR');
        $dollar = $this->supplier('مورد الزيوت التجريبي', 'DEMO-USD');
        $local  = $this->supplier('المورد المحلي التجريبي', 'DEMO-YER');

        $rates = model(PurchaseFxRate::class);
        $seedSar = !$existing || $this->db->table('purchase_fx_rates')->where('currency_code', 'SAR')->countAllResults() === 0;
        $seedUsd = !$existing || $this->db->table('purchase_fx_rates')->where('currency_code', 'USD')->countAllResults() === 0;
        if ($seedSar) {
            $rates->recordManual('SAR', '413', $yesterday, 'DEMO-SAR-413', $actor, $this->key(), $now);
        }
        if ($seedUsd) {
            $rates->recordManual('USD', '1400', $yesterday, 'DEMO-USD-1400', $actor, $this->key(), $now);
        }
        $sar = $this->receive($saudi, $location, $actor, 'DEMO-SAR-100', 'SAR', $seedSar ? $yesterday : $now, $now, [[$milk, '250', '0.40']]);
        $usd = $this->receive($dollar, $location, $actor, 'DEMO-USD-20', 'USD', $seedUsd ? $yesterday : $now, $now, [[$oil, '20', '1']]);
        $this->receive($local, $location, $actor, 'DEMO-YER-STOCK', 'YER', $now, $now, [
            [$rice, '30', '450'], [$water, '48', '100'], [$biscuit, '24', '160'], [$tea, '18', '300'],
        ]);

        $pricing = model(FxRetail::class);
        if (!$existing) {
            $pricing->configure(100, true);
        }

        foreach ([[$milk, $sar, '50'], [$oil, $usd, '400']] as [$item, $invoice, $margin]) {
            $lineId = (int) model(PurchaseCurrencyInvoice::class)->lines($invoice)[0]['line_id'];
            $pricing->source($item, 'YER', '', '', 'fixed', $margin, $actor, $lineId);
        }
        $pricing->source($rice, 'YER', '450', 'DEMO-LOCAL-PRICE', 'manual', '0', $actor);
        if ($seedSar) {
            $rates->recordManual('SAR', '450', $now, 'DEMO-SAR-450', $actor, $this->key(), $now);
        }
        if ($seedUsd) {
            $rates->recordManual('USD', '1450', $now, 'DEMO-USD-1450', $actor, $this->key(), $now);
        }

        $drawer = $existing ? '' : (string) $this->drawer($actor, $now->setTime(0, 0)->format('Y-m-d H:i:s'));
        $payables = model(SupplierPayable::class);
        $payables->open($sar, $soon, $actor, $this->key(), $payables->paymentInput([
            'payment_method' => $existing ? 'bank' : 'cash', 'payment_date' => $today, 'payment_currency' => 'YER',
            'invoice_amount' => '40', 'payment_amount' => '18000', 'cash_up_id' => $drawer,
            'reference'      => 'DEMO-SAR-PAY-40',
        ]));
        $payables->open($usd, '', $actor, $this->key(), null);

        $this->sell($actor, $location, [[$milk, '2', '200'], [$rice, '1', '600']], NEW_ENTRY, '1000');
        $invoice = $this->sell($actor, $location, [[$rice, '1', '600']], $credit, '0', '600.00', $soon);
        $this->require(
            model(Customer_collection::class)->record($invoice, $actor, '250.00', $this->uuid()) > 0,
            'Unable to record the sample customer payment.',
        );
        $followup = CollectionFollowupInput::parse([
            'action'  => 'record', 'revision' => '0', 'channel' => 'in_person', 'outcome' => 'promised',
            'note'    => 'وعد سداد تجريبي للرصيد المتبقي، دون إرسال أي إشعار.',
            'next_on' => $soon, 'promise_on' => $soon, 'promise_amount' => '350',
        ], $today);
        model(Customer_collection_followup::class)->saveEvent(
            $credit,
            $actor,
            'مدير التجربة',
            $followup,
            $now->format('Y-m-d H:i:s'),
        );

        $oldBalance = model(Customer_opening_balance::class);
        $preview    = $oldBalance->preview([[(string) $opening, 'DEMO-OPEN-800', '800', $overdue]], $overdue);
        $oldBalance->approve($this->key(), $actor, $preview['rows']);

        if ($existing) {
            foreach ([$open, $covered] as $item) {
                $this->require(model(InventoryScopedPolicy::class)->saveRule('item', (string) $item, 'warn', null, $actor),
                    'Unable to set the deficit policy for a demo item.');
            }
        } else {
            $this->require(model(Inventory_policy_change::class)->setMode('warn', $actor), 'Unable to set the demo deficit policy.');
        }
        $this->sell($actor, $location, [[$open, '2', '300'], [$covered, '3', '350']], NEW_ENTRY, '1650');
        $this->receive($local, $location, $actor, 'DEMO-COVER-5', 'YER', $now, $now, [[$covered, '5', '240']]);

        $this->require($app->batch_save([self::MARKER => self::VERSION]), 'Unable to save demo installation marker.');
    }

    private function barcode(int $number): string
    {
        $body = sprintf('2000000%05d', $number);
        $sum  = 0;

        for ($index = 0; $index < strlen($body); $index++) {
            $sum += (int) $body[$index] * ($index % 2 === 0 ? 1 : 3);
        }
        return $body . ((10 - $sum % 10) % 10);
    }

    private function item(int $number, string $name, string $category, string $price, string $cost): int
    {
        $data = [
            'name'          => self::usesExistingDatabase() ? 'تجربة - ' . $name : $name,
            'category'      => $category, 'item_number' => $this->barcode($number),
            'description'   => 'بيانات تجربة فقط', 'cost_price' => $cost, 'unit_price' => $price,
            'reorder_level' => '5', 'receiving_quantity' => '1', 'qty_per_pack' => '1', 'pack_name' => 'حبة',
        ];
        $this->require(model(Item::class)->save_value($data), 'Unable to create demo item ' . $number);

        return (int) $data['item_id'];
    }

    private function customer(string $first, string $last, string $account): int
    {
        $person   = $this->person($first, $last);
        $customer = ['account_number' => $account, 'taxable' => 0];
        $this->require(model(Customer::class)->saveCustomer($person, $customer), 'Unable to create demo customer.');

        return (int) $person['person_id'];
    }

    private function supplier(string $name, string $account): int
    {
        $person   = $this->person('مسؤول', 'تجريبي');
        $supplier = ['company_name' => $name, 'account_number' => $account, 'agency_name' => '', 'category' => GOODS_SUPPLIER];
        $this->require(model(Supplier::class)->save_supplier($person, $supplier), 'Unable to create demo supplier.');

        return (int) $person['person_id'];
    }

    private function person(string $first, string $last): array
    {
        return ['first_name' => $first, 'last_name' => $last,
            'phone_number'   => '', 'email' => '', 'address_1' => '', 'address_2' => '',
            'city'           => '', 'state' => '', 'zip' => '', 'country' => '', 'comments' => 'بيانات افتراضية'];
    }

    private function receive(
        int $supplier,
        int $location,
        int $actor,
        string $reference,
        string $currency,
        DateTimeImmutable $date,
        DateTimeImmutable $now,
        array $items,
    ): int {
        $quote = model(PurchaseFxRate::class)->snapshot($currency, PurchaseInvoiceInput::quoteTime($date, $now), $now);
        $lines = $cart = [];
        $total = '0.0000';

        foreach ($items as $index => [$itemId, $quantity, $originalUnit]) {
            $line          = PurchaseInvoiceInput::buildLine($quantity, $originalUnit, '0', 'fixed', '0', $quote);
            $lines[$index] = ['item_id' => $itemId, 'location_id' => $location] + $line;
            $cart[$index]  = [
                'line'     => $index, 'item_id' => $itemId, 'item_location' => $location,
                'quantity' => $quantity, 'receiving_quantity' => '1', 'description' => '', 'serialnumber' => '',
                'price'    => $line['historical_yer_unit_cost'], 'total' => $line['historical_yer_total'],
                'discount' => '0', 'discount_type' => FIXED,
            ];
            $total = bcadd($total, $line['original_line_total'], 4);
        }
        $receipt = model(Receiving::class)->save_value(
            $cart,
            $supplier,
            $actor,
            'توريد تجريبي',
            $reference,
            '',
            requestKey: $this->key(),
            stockMode: 'receive',
            purchaseInvoice: [
                'reference' => $reference, 'date' => $date->format('Y-m-d'), 'quote' => $quote, 'lines' => $lines, 'total' => $total,
            ],
        );
        $invoice = $receipt > 0 ? model(PurchaseCurrencyInvoice::class)->forReceiving($receipt) : null;
        $this->require($invoice !== null, 'Unable to receive demo invoice ' . $reference);

        return (int) $invoice['invoice_id'];
    }

    private function sell(
        int $actor,
        int $location,
        array $items,
        int $customer,
        string $cash,
        ?string $due = null,
        ?string $date = null,
    ): int {
        $cart = [];

        foreach ($items as $index => [$itemId, $quantity, $price]) {
            $item         = model(Item::class)->getInfo($itemId);
            $cart[$index] = [
                'line'          => $index, 'item_id' => $itemId, 'item_location' => $location,
                'quantity'      => $quantity, 'description' => '', 'serialnumber' => '',
                'price'         => $price, 'cost_price' => $item->cost_price, 'discount' => '0',
                'discount_type' => FIXED, 'print_option' => 0,
            ];
        }
        helper('text');
        $taxes    = [[], []];
        $status   = (string) COMPLETED;
        $payments = $cash === '0' ? [] : [[
            'payment_type' => lang('Sales.cash'), 'payment_amount' => $cash,
            'cash_refund'  => '0', 'cash_adjustment' => '0',
        ]];
        $sale = model(Sale::class)->save_value(
            NEW_ENTRY,
            $status,
            $cart,
            $customer,
            $actor,
            'بيع تجريبي',
            $due === null ? null : 'DEMO-CREDIT-600',
            null,
            null,
            $due === null ? SALE_TYPE_POS : SALE_TYPE_INVOICE,
            $payments,
            null,
            $taxes,
            receivableAmount: $due,
            receivableDueDate: $date,
        );
        $this->require($sale > 0, 'Unable to post demo sale: ' . $sale);

        return $sale;
    }

    private function drawer(int $actor, string $date): int
    {
        $data = [
            'open_date'           => $date, 'close_date' => null, 'open_amount_cash' => '50000', 'transfer_amount_cash' => '0',
            'closed_amount_cash'  => '0', 'closed_amount_due' => '0', 'closed_amount_card' => '0', 'closed_amount_check' => '0',
            'closed_amount_total' => '0', 'note' => 0, 'description' => 'درج تجريبي', 'open_employee_id' => $actor,
            'close_employee_id'   => $actor, 'deleted' => 0,
        ];
        $this->require(model(Cashup::class)->save_value($data), 'Unable to open demo cash drawer.');

        return (int) $data['cashup_id'];
    }

    private function key(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function uuid(): string
    {
        $bytes    = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function require(bool $valid, string $message): void
    {
        if (!$valid) {
            throw new RuntimeException($message);
        }
    }
}

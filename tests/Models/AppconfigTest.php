<?php

declare(strict_types=1);

namespace Tests\Models;

use App\Models\Appconfig;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\OSPOS;
use Tests\Support\DatabaseBootstrapTrait;

class AppconfigTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;

    protected $migrate = true;
    protected $migrateOnce = true;
    protected $seed = '';
    protected $seedOnce = true;
    protected $refresh = true;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();
    }

    private function appconfig(): Appconfig
    {
        return model(Appconfig::class);
    }

    public function testBatchSave_PersistsAllKeysAndRefreshesCachedSettings(): void
    {
        $appconfig = $this->appconfig();
        $prefix    = uniqid('ospos_batch_');
        $keyA      = $prefix . 'alpha';
        $keyB      = $prefix . 'beta';
        $keyC      = $prefix . 'gamma';

        $success = $appconfig->batch_save([
            $keyA => 'value-a',
            $keyB => 'value-b',
            $keyC => 'value-c',
        ]);

        $this->assertTrue($success);

        // Every key was written to the database.
        $this->assertSame('value-a', $appconfig->get_value($keyA));
        $this->assertSame('value-b', $appconfig->get_value($keyB));
        $this->assertSame('value-c', $appconfig->get_value($keyC));

        // The cached settings were refreshed after the transaction, so a
        // consumer reading config(OSPOS::class)->settings sees the new values.
        $settings = config(OSPOS::class)->settings;
        $this->assertSame('value-a', $settings[$keyA]);
        $this->assertSame('value-b', $settings[$keyB]);
        $this->assertSame('value-c', $settings[$keyC]);
    }

    public function testSave_RefreshesCachedSettings(): void
    {
        $appconfig = $this->appconfig();
        $key       = uniqid('ospos_single_');

        $success = $appconfig->save([$key => 'single-value']);

        $this->assertTrue($success);
        $this->assertSame('single-value', $appconfig->get_value($key));
        $this->assertSame('single-value', config(OSPOS::class)->settings[$key]);
    }

    public function testInitializeFreshShopSettings_AppliesYemenDefaultsOnlyToUnconfiguredShop(): void
    {
        $appconfig = $this->appconfig();
        $taxDecimals = $appconfig->get_value('tax_decimals');
        $expected = [
            'company'           => 'epro POS',
            'language'          => 'arabic',
            'language_code'     => 'ar-EG',
            'number_locale'     => 'en_US',
            'currency_symbol'   => 'ر.ي',
            'currency_code'     => 'YER',
            'currency_decimals' => '0',
            'cash_decimals'     => '0',
            'timezone'          => 'Asia/Aden',
            'dateformat'        => 'Y-m-d',
            'country_codes'     => 'YE',
            'category_dropdown' => '1',
        ];

        $this->assertTrue($appconfig->db->transBegin());
        try {
            $this->assertTrue($appconfig->initializeFreshShopSettings());
            foreach ($expected as $key => $value) {
                $this->assertSame($value, $appconfig->get_value($key), $key);
            }
            $this->assertSame($taxDecimals, $appconfig->get_value('tax_decimals'));
            $this->assertFalse($appconfig->initializeFreshShopSettings(), 'Must refuse repeat initialization.');
        } finally {
            $appconfig->db->transRollback();
        }
        $this->assertSame('Open Source Point of Sale', $appconfig->get_value('company'));
        $this->assertSame('en', $appconfig->get_value('language_code'));
        $this->assertSame('$', $appconfig->get_value('currency_symbol'));
    }

    public function testInitializeFreshShopSettings_RejectsCustomizedSettingsWithoutChangingOtherRows(): void
    {
        $appconfig = $this->appconfig();
        $this->assertTrue($appconfig->db->transBegin());
        try {
            $this->assertTrue($appconfig->db->table('app_config')->where('key', 'timezone')->update(['value' => 'Europe/London']));
            $this->assertFalse($appconfig->initializeFreshShopSettings());
            $this->assertSame('Europe/London', $appconfig->get_value('timezone'));
            $this->assertSame('Open Source Point of Sale', $appconfig->get_value('company'));
            $this->assertSame('en', $appconfig->get_value('language_code'));
            $this->assertSame('$', $appconfig->get_value('currency_symbol'));
            $this->assertSame('', $appconfig->get_value('category_dropdown'));
        } finally {
            $appconfig->db->transRollback();
        }
    }
}

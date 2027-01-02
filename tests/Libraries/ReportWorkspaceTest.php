<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\ReportWorkspace;
use CodeIgniter\Test\CIUnitTestCase;
use Config\ReportPermissions;

final class ReportWorkspaceTest extends CIUnitTestCase
{
    public function testCatalogCoversAllExistingReportModesWithoutAddingAccess(): void
    {
        helper(['url', 'locale']);
        $permissions = config(ReportPermissions::class)->routes;
        $catalog     = ReportWorkspace::catalog(array_values($permissions));

        $this->assertCount(20, $catalog);
        $this->assertSame(31, count($catalog) + count(array_filter($catalog, static fn(array $entry): bool => $entry['chart'])));
        $this->assertCount(5, ReportWorkspace::groups());
        foreach ($catalog as $route => $entry) {
            $this->assertArrayHasKey($route, $permissions);
            $this->assertSame($route, $entry['route']);
            $this->assertArrayHasKey($entry['group'], ReportWorkspace::groups());
        }
        $this->assertSame([], ReportWorkspace::catalog(['reports']));
        $sales = ReportWorkspace::catalog(['reports', 'reports_sales']);
        $this->assertSame(['summary_sales', 'detailed_sales', 'detailed_item_sales'], array_keys($sales));
        $this->assertArrayNotHasKey('summary_customers', $sales);
    }

    public function testCatalog_IncludesSupplierReportOnlyWhenExistingAccessWasVerified(): void
    {
        helper(['url', 'locale']);
        $this->assertArrayNotHasKey('purchase-supplier-reports', ReportWorkspace::catalog(['reports']));
        $catalog = ReportWorkspace::catalog(['reports'], true);
        $report = $catalog['purchase-supplier-reports'];
        $url = ReportWorkspace::url($report, ['2027-01-01', '2027-01-02'], false);
        $this->assertStringContainsString('/purchase-supplier-reports?from=2027-01-01&through=2027-01-02', $url);
    }

    public function testDateParametersPreserveFullDayAndExplicitTimestamp(): void
    {
        $this->assertSame('2026-12-31 00:00:00', ReportWorkspace::dateParameter('2026-12-31', true, false));
        $this->assertSame('2026-12-31 23:59:59', ReportWorkspace::dateParameter('2026-12-31', true, true));
        $this->assertSame('2026-12-31 08:15:37', ReportWorkspace::dateParameter('2026-12-31T08:15:37', true, true));
        $this->assertSame('2026-12-31', ReportWorkspace::dateParameter('2026-12-31T08:15:37', false, false));
    }
}

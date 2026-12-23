<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->setDefaultController('Login');

$routes->get('/', 'Login::index');
$routes->get('login', 'Login::index');
$routes->post('login', 'Login::index');
$routes->post('migrate', 'Login::migrate');
$routes->get('cash_drawers', 'Cash_drawers::getIndex');
$routes->get('cashups', 'Cashups::getWorkspace');
$routes->get('cashups/history', 'Cashups::getIndex');
$routes->get('cashups/search', 'Cashups::getSearch');
$routes->get('cashups/view', 'Cashups::getView');
$routes->get('cashups/view/(:num)', 'Cashups::getView/$1');
$routes->post('cashups/save/-1', 'Cashups::postSave');
$routes->post('cashups/save', 'Cashups::postSave');
$routes->post('cashups/save/(:num)', 'Cashups::postSave/$1');
$routes->post('cashups/delete', 'Cashups::postDelete');
$routes->get('cashups/checkNumeric', 'Cashups::getCheckNumeric');
$routes->get('cashups/row/(:num)', 'Cashups::getRow/$1');
$routes->post('cashups/ajax_cashup_total', 'Cashups::postAjax_cashup_total');
$routes->post('cash_drawers/configure', 'Cash_drawers::postConfigure');
$routes->post('cash_drawers/open', 'Cash_drawers::postOpen');
$routes->post('cash_drawers/movement', 'Cash_drawers::postMovement');
$routes->post('cash_drawers/close', 'Cash_drawers::postClose');
$routes->get('purchase-fx', 'Purchase_fx::getIndex');
$routes->post('purchase-fx/record', 'Purchase_fx::postRecord');
$routes->get('purchase-supplier-reports', 'Purchase_supplier_reports::getIndex');
$routes->get('purchase-supplier-reports/print', 'Purchase_supplier_reports::getPrint');
$routes->get('purchase-supplier-reports/export', 'Purchase_supplier_reports::getExport');
$routes->get('fx-retail', 'Fx_retail::getIndex');
$routes->get('fx-retail/batch/(:num)', 'Fx_retail::getBatch/$1');
$routes->get('office/payment-methods', 'Sale_payment_settings::getIndex');
$routes->post('office/payment-methods', 'Sale_payment_settings::postUpdateSettings');
$routes->get('office/print-settings', 'Print_settings::getIndex');
$routes->post('office/print-settings', 'Print_settings::postUpdateSettings');
$routes->get('office/pricing-settings', 'Pricing_settings::getIndex');
$routes->post('office/pricing-settings', 'Pricing_settings::postUpdateSettings');
$routes->post('fx-retail/settings', 'Pricing_settings::postUpdateSettings');
$routes->post('fx-retail/source', 'Fx_retail::postSource');
$routes->post('fx-retail/preview', 'Fx_retail::postPreview');
$routes->post('fx-retail/approve', 'Fx_retail::postApprove');
$routes->post('fx-retail/reverse/(:num)', 'Fx_retail::postReverse/$1');
$routes->get('supplier-payables', 'Supplier_payables::getIndex');
$routes->get('purchase-invoices/(:num)/document', 'Supplier_payables::getPurchaseDocument/$1');
$routes->get('supplier-payables/invoice/(:num)', 'Supplier_payables::getInvoice/$1');
$routes->get('supplier-payables/invoice/(:num)/voucher/(:num)', 'Supplier_payables::getVoucher/$1/$2');
$routes->post('supplier-payables/invoice/(:num)/open', 'Supplier_payables::postOpen/$1');
$routes->post('supplier-payables/invoice/(:num)/pay', 'Supplier_payables::postPay/$1');
$routes->post('supplier-payables/invoice/(:num)/reverse/(:num)', 'Supplier_payables::postReverse/$1/$2');
$routes->get('opening-balances', 'Opening_balances::getIndex');
$routes->post('opening-balances/preview', 'Opening_balances::postPreview');
$routes->post('opening-balances/approve', 'Opening_balances::postApprove');
$routes->get('collections/account/(:num)', 'Collections::getAccount/$1');
$routes->post('collections/account/(:num)', 'Collections::postAccount/$1');
$routes->get('collections/opening/(:num)', 'Collections::getOpening/$1');
$routes->post('collections/opening/(:num)', 'Collections::postOpening/$1');
$routes->get('collections/collect/(:num)', 'Collections::getCollect/$1');
$routes->post('collections/collect/(:num)', 'Collections::postCollect/$1');
$routes->get('collections/receipt/(:num)', 'Collections::getReceipt/$1');
$routes->get('collections/correction/(:num)', 'Collections::getCorrection/$1');
$routes->post('collections/correction/(:num)', 'Collections::postCorrection/$1');

$routes->add('no_access/index/(:segment)', 'No_access::getIndex/$1');
$routes->add('no_access/index/(:segment)/(:segment)', 'No_access::getIndex/$1/$2');
// CI 4.7.7 correctly excludes explicitly mapped controllers from improved auto-routing.
// Preserve the existing permission-denied redirects as read-only routes.
$routes->get('no_access', 'No_access::getIndex');
$routes->get('no_access/index', 'No_access::getIndex');
$routes->get('no_access/(:segment)', 'No_access::getIndex/$1');
$routes->get('no_access/(:segment)/(:segment)', 'No_access::getIndex/$1/$2');

// Improved auto-routing excludes controllers that already have defined routes.
$routes->get('reports', 'Reports::getIndex');
$routes->get('reports/get_detailed_sales_row/(:num)', 'Reports::getGet_detailed_sales_row/$1');
$routes->get('reports/get_detailed_receivings_row/(:num)', 'Reports::getGet_detailed_receivings_row/$1');

$routes->get('reports/summary_payments/(:segment)/(:segment)', 'Reports::summary_payments/$1/$2');
$routes->get('reports/summary_payments/(:segment)/(:segment)/0/all/0', 'Reports::summary_payments/$1/$2');

$routes->add('reports/summary_(:any)/(:any)/(:any)', 'Reports::Summary_$1/$2/$3/$4');
$routes->add('reports/summary_expenses_categories', 'Reports::date_input_only');
$routes->add('reports/summary_payments', 'Reports::date_input_only');
$routes->add('reports/summary_discounts', 'Reports::summary_discounts_input');
$routes->add('reports/summary_(:any)', 'Reports::date_input');

$routes->add('reports/graphical_(:any)/(:any)/(:any)', 'Reports::Graphical_$1/$2/$3/$4');
$routes->add('reports/graphical_summary_expenses_categories', 'Reports::date_input_only');
$routes->add('reports/graphical_summary_discounts', 'Reports::summary_discounts_input');
$routes->add('reports/graphical_(:any)', 'Reports::date_input');

$routes->add('reports/inventory_(:any)/(:any)', 'Reports::Inventory_$1/$2');
$routes->add('reports/inventory_low', 'Reports::inventory_low');
$routes->add('reports/inventory_summary', 'Reports::inventory_summary_input');
$routes->add('reports/inventory_summary/(:any)/(:any)/(:any)', 'Reports::inventory_summary/$1/$2/$3');

$routes->add('reports/detailed_item_sales', 'Reports::dateInputItemSales');
$routes->add('reports/detailed_item_sales/(:segment)/(:segment)/(:segment)/(:segment)/(:segment)', 'Reports::detailedItemSales/$1/$2/$3/$4/$5');
$routes->add('reports/detailed_(:any)/(:any)/(:any)/(:any)', 'Reports::Detailed_$1/$2/$3/$4');
$routes->add('reports/detailed_sales', 'Reports::date_input_sales');
$routes->add('reports/detailed_receivings', 'Reports::date_input_recv');

$routes->add('reports/specific_(:any)/(:any)/(:any)/(:any)', 'Reports::Specific_$1/$2/$3/$4');
$routes->add('reports/specific_customers', 'Reports::specific_customer_input');
$routes->add('reports/specific_employees', 'Reports::specific_employee_input');
$routes->add('reports/specific_discounts', 'Reports::specific_discount_input');
$routes->add('reports/specific_suppliers', 'Reports::specific_supplier_input');

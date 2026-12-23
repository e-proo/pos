<?php
use App\Libraries\FinancialPrint;
use App\Libraries\PrintDocument;
$detailMode = isset($headers['details']);
$summaryValues = $detailMode ? $overall_summary_data : $summary_data;
$base = PrintDocument::document($config, $title, [], ['subtitle'=>$subtitle,'currency'=>$config['currency_code'] ?? '']);
$payload = [
    'document'=>$base,
    'summary'=>array_map(static fn($key,$value)=>[lang('Reports.'.$key),$key==='total_quantity'?(string)$value:to_currency($value)],
        array_keys($summaryValues),array_values($summaryValues)),
    'details'=>$detailMode?$details_data:[],
    'detailHeaders'=>$detailMode?$headers['details']:[],
    'rewards'=>$detailMode&&!empty($config['customer_reward_enable'])?($details_data_rewards ?? []):[],
    'rewardHeaders'=>$detailMode&&!empty($config['customer_reward_enable'])?($headers['details_rewards'] ?? []):[],
    'labels'=>['details'=>FinancialPrint::label('details'),'summary'=>FinancialPrint::label('summary_heading'),'rewards'=>FinancialPrint::label('rewards_heading'),'id'=>lang('Common.id'),
        'barcode'=>lang('Reports.item_number'),'name'=>lang('Reports.name'),'description'=>lang('Reports.description'),'search'=>FinancialPrint::label('search'),'empty'=>FinancialPrint::label('empty'),'limit'=>FinancialPrint::label('limit'),
        'periodTotals'=>FinancialPrint::label('period_totals'),'filtered'=>FinancialPrint::label('local_filter_note')],
];
?>
<?= view('partial/financial_print_dialog',[
    'printId'=>'financial-tabular-print','renderer'=>'report-local','printMode'=>'local','pdfDataUrl'=>current_url(),
    'choices'=>$detailMode?['summary'=>FinancialPrint::label('summary'),'all'=>FinancialPrint::label('summary_details')]:[],
    'selectedScope'=>'all',
], ['saveData'=>false]) ?>
<script type="application/json" id="financial-tabular-model"><?= json_encode($payload,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="<?= esc(base_url('js/pos-financial-tabular-print.js'),'attr') ?>" defer></script>

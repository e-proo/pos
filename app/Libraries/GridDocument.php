<?php
declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;

/** Public presentation projection from already authorized, limited query results. */
final class GridDocument
{
    public const LIMIT = 5000;

    public static function requested(): bool
    {
        return request()->getGet('format') === 'pdf-data';
    }

    public static function tooMany(ResponseInterface $response): ResponseInterface
    {
        return $response->setHeader('Cache-Control','private, no-store')->setStatusCode(422)
            ->setJSON(['error'=>FinancialPrint::label('limit')]);
    }

    /** Columns and rows are positional and contain only display values, not actions or internal identifiers. */
    public static function respond(ResponseInterface $response, string $title, array $columns, array $rows, array $numeric = [], string $subtitle = '', array $summary = []): ResponseInterface
    {
        if (count($rows)>self::LIMIT) return self::tooMany($response);
        $sections=[['type'=>'table','title'=>'','columns'=>$columns,'rows'=>array_map(
            static fn(array $row): array=>array_map(static fn($value):string=>(string)($value ?? '—'),$row),$rows
        ),'numeric'=>$numeric,'empty'=>FinancialPrint::label('empty')]];
        if($summary!==[])$sections[]=FinancialPrint::pairs($summary,FinancialPrint::label('full_totals'));
        $settings=config(OSPOS::class)->settings;
        return $response->setHeader('Cache-Control','private, no-store')->setJSON(PrintDocument::document($settings,$title,$sections,[
            'subtitle'=>$subtitle,'scopeLabel'=>FinancialPrint::label('all_matching'),'currency'=>(string)($settings['currency_code']??''),
        ]));
    }
}

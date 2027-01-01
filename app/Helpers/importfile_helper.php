<?php

function generateImportItemsCsv(array $stockLocations, array $attributes): string
{
    $csvHeaders = pack('CCC', 0xef, 0xbb, 0xbf);    // Encode the Byte-Order Mark (BOM) so that UTF-8 File headers display properly in Microsoft Excel
    $csvHeaders .= 'Id,Barcode,"Item Name",Category,"Supplier ID","Cost Price","Unit Price","Tax 1 Name","Tax 1 Percent","Tax 2 Name","Tax 2 Percent","Reorder Level",Description,"Allow Alt Description","Item has Serial Number",Image,HSN';
    $csvHeaders .= generateStockLocationHeaders($stockLocations);
    $csvHeaders .= generateAttributeHeaders($attributes);

    return $csvHeaders;
}

/**
 * Arabic headings follow the canonical item import schema, including
 * authorized stock locations and current attribute definitions.
 */
function itemImportArabicHeaders(array $locations, array $attributes, bool $extended = false): array
{
    $labels = [
        'Id'                     => 'معرف الصنف',
        'Barcode'                => 'الباركود',
        'Item Name'              => 'اسم الصنف',
        'Category'               => 'التصنيف',
        'Supplier ID'            => 'معرف المورد',
        'Cost Price'             => 'سعر التكلفة',
        'Unit Price'             => 'سعر البيع',
        'Tax 1 Name'             => 'اسم الضريبة الأولى',
        'Tax 1 Percent'          => 'نسبة الضريبة الأولى',
        'Tax 2 Name'             => 'اسم الضريبة الثانية',
        'Tax 2 Percent'          => 'نسبة الضريبة الثانية',
        'Reorder Level'          => 'حد إعادة الطلب',
        'Description'            => 'الوصف',
        'Allow Alt Description'  => 'السماح بوصف بديل',
        'Item has Serial Number' => 'له رقم تسلسلي',
        'Image'                  => 'اسم ملف الصورة',
        'HSN'                    => 'رمز HSN',
    ];

    $headers = str_getcsv(substr(generateImportItemsCsv($locations, $attributes), 3), ',', '"', '');
    $result  = [];

    foreach ($headers as $header) {
        $result[$header] = $labels[$header] ?? (str_starts_with($header, 'location_')
            ? 'الكمية في: ' . substr($header, 9)
            : 'خاصية: ' . substr($header, 10));
    }

    if ($extended) {
        $result['Cost SAR']      = 'تكلفة الوحدة الأساسية (ريال سعودي)';
        $result['Cost USD']      = 'تكلفة الوحدة الأساسية (دولار)';
        $result['Base Unit']     = 'وحدة المخزون الأساسية';
        $result['Purchase Unit'] = 'رقم وحدة الشراء الافتراضية';

        for ($slot = 1; $slot <= 12; $slot++) {
            $result["Unit {$slot} Name"]    = "الوحدة {$slot} - الاسم";
            $result["Unit {$slot} Factor"]  = "الوحدة {$slot} - عدد وحدات الأساس";
            $result["Unit {$slot} Price"]   = "الوحدة {$slot} - سعر البيع";
            $result["Unit {$slot} Barcode"] = "الوحدة {$slot} - الباركود";
        }
    }

    return $result;
}

/**
 * Explicit extended columns only; legacy CSV remains accepted unchanged.
 */
function itemImportExtendedHeadersValid(array $headers, array $locations, array $attributes): bool
{
    $allowed = array_keys(itemImportArabicHeaders($locations, $attributes, true));

    if (!$headers || count($headers) !== count(array_unique($headers)) || array_diff($headers, $allowed)) {
        return false;
    }
    if (!in_array('Id', $headers, true) && !in_array('Item Name', $headers, true)) {
        return false;
    }

    for ($slot = 1; $slot <= 12; $slot++) {
        $name   = "Unit {$slot} Name";
        $factor = "Unit {$slot} Factor";

        if ((in_array("Unit {$slot} Price", $headers, true) || in_array("Unit {$slot} Barcode", $headers, true) || in_array($factor, $headers, true))
            && !in_array($name, $headers, true)) {
            return false;
        }
    }

    return true;
}

function generateStockLocationHeaders(array $locations): string
{
    $locationHeaders = '';

    foreach (array_unique($locations) as $locationName) {
        $locationHeaders .= ',"location_' . str_replace('"', '""', $locationName) . '"';
    }

    return $locationHeaders;
}

function generateAttributeHeaders(array $attributeNames): string
{
    $attributeHeaders = '';
    unset($attributeNames[-1]);

    foreach (array_unique($attributeNames) as $attributeName) {
        $attributeHeaders .= ',"attribute_' . str_replace('"', '""', $attributeName) . '"';
    }

    return $attributeHeaders;
}

/**
 * Processes a CSV file and returns it.
 * @return array A multidimensional array of rows found within the file and their associative key/value pairs.
 */
function getCsvFile(string $fileName, array &$failedLines = [], array &$headers = []): array
{
    $csvRows = [];

    if (($csvFile = fopen($fileName, 'r')) !== false) {
        helper('security');

        // Skip Byte-Order Mark
        if (bomExists($csvFile)) {
            fseek($csvFile, 3);
        }

        $parsedHeaders = fgetcsv($csvFile, 0, ',', '"', '');

        if (!is_array($parsedHeaders) || $parsedHeaders === [null]
            || count($parsedHeaders) > \App\Libraries\SafeCsvUpload::MAX_COLUMNS
            || count(array_unique($parsedHeaders)) !== count($parsedHeaders)) {
            fclose($csvFile);

            return $csvRows;
        }

        $headers = $parsedHeaders;
        $rowIndex = 0;

        while (($row = fgetcsv($csvFile, 0, ',', '"', '')) !== false) {
            if ($rowIndex >= \App\Libraries\SafeCsvUpload::MAX_ROWS) {
                $failedLines[] = $rowIndex + 2;
                break;
            }
            if ($row !== [null]) {
                if (is_array($row) && count($headers) === count($row)) {
                    $csvRows[$rowIndex] = array_combine($headers, $row);
                } else {
                    $failedLines[] = $rowIndex + 2;
                }
            }

            ++$rowIndex;
        }

        fclose($csvFile);
    }

    return $csvRows;
}

function bomExists(mixed &$fileHandle): bool
{
    $candidate = fread($fileHandle, 3);

    rewind($fileHandle);

    $bom = pack('CCC', 0xef, 0xbb, 0xbf);

    return 0 === strncmp($candidate, $bom, 3);
}

/**
 * Checks that the parsed item import rows expose the columns the current
 * template requires. A file whose header row does not match the template
 * (for example when the "Id" column is missing, an attribute column was
 * renamed, or a stock location was added since the file was last downloaded)
 * would otherwise trigger "Undefined array key" errors while building each
 * item. The required columns are derived from generateImportItemsCsv(),
 * the same function that builds the downloadable template, so location and
 * attribute columns stay in sync automatically.
 *
 * @param array $csvRows Rows returned by getCsvFile().
 * @param array $stockLocations Stock locations, as returned by Stock_location::get_allowed_locations().
 * @param array $attributeNames Attribute definition names, as returned by Attribute::get_definition_names().
 * @return bool True when the required columns are present.
 */
function csvImportHasRequiredItemHeaders(array $csvRows, array $stockLocations, array $attributeNames): bool
{
    if (empty($csvRows)) {
        return false;
    }

    $templateHeaderLine = substr(generateImportItemsCsv($stockLocations, $attributeNames), 3);
    $requiredHeaders = str_getcsv($templateHeaderLine, ',', '"', '\\');

    $presentHeaders = array_keys(reset($csvRows));

    return empty(array_diff($requiredHeaders, $presentHeaders));
}

<?php

return [
    'block' => 'Prevent sales that exceed recorded stock',
    'explanation' => 'This applies to completed sales only. Reorder-level notices are not a sales restriction.',
    'request_invalid' => 'This request does not match the current sale. Review the register before submitting again.',
    'silent' => 'Allow negative stock without an extra warning',
    'stock_shortfall' => 'The sale was not saved: one or more items exceed the stock in the selected location. Review the quantities.',
    'stock_shortfall_detail' => 'Sale not saved: {0} at {1}. Available: {2}. Requested: {3}.',
    'title' => 'Inventory sales policy',
    'warn' => 'Allow negative stock with a warning',
];

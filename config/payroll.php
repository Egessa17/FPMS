<?php

$common = [
    'employee_nssf_percent' => '5', 'employer_nssf_percent' => '10', 'secondary_paye_percent' => '30',
    'surcharge_threshold' => '10000000.00', 'surcharge_percent' => '10',
    'non_resident' => [
        ['floor' => '0.00', 'base' => '0.00', 'percent' => '10'],
        ['floor' => '335000.00', 'base' => '33500.00', 'percent' => '20'],
        ['floor' => '410000.00', 'base' => '48500.00', 'percent' => '30'],
    ],
];

return ['rate_sets' => [
    ['effective_from' => '2025-07-01', 'source' => 'https://ura.go.ug/wp-content/uploads/2024/12/Withholding-Tax-FY-2024-25.pdf ; https://www.nssfug.org/about-us/membership/',
        'rules' => $common + ['resident' => [
            ['floor' => '0.00', 'base' => '0.00', 'percent' => '0'],
            ['floor' => '235000.00', 'base' => '0.00', 'percent' => '10'],
            ['floor' => '335000.00', 'base' => '10000.00', 'percent' => '20'],
            ['floor' => '410000.00', 'base' => '25000.00', 'percent' => '30'],
        ]]],
    ['effective_from' => '2026-07-01', 'source' => 'https://ura.go.ug/en/changes-to-paye-return-form-following-the-income-tax-amendment-act-2026/ ; https://ura.go.ug/en/domestic-taxes/paye-rates/ ; https://www.nssfug.org/about-us/membership/',
        'rules' => $common + ['resident' => [
            ['floor' => '0.00', 'base' => '0.00', 'percent' => '0'],
            ['floor' => '335000.00', 'base' => '0.00', 'percent' => '20'],
            ['floor' => '410000.00', 'base' => '15000.00', 'percent' => '25'],
            ['floor' => '485000.00', 'base' => '33750.00', 'percent' => '30'],
        ]]],
]];

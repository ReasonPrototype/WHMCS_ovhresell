<?php

require __DIR__ . '/assert.php';
require __DIR__ . '/../lib/ConfigOptions.php';

use OvhVps\ConfigOptions;

$disk = static fn (string $label, string $code): array => ['label' => $label, 'kind' => 'option', 'ovh_option_plan_code' => $code];

// Unchanged names keep their sub-option (and so their price).
check('same name is kept', ConfigOptions::planDropdown(
    ['None' => 1, 'Disk 100GB' => 2],
    ['Disk 100GB' => 'disk-100'],
    [$disk('None', ''), $disk('Disk 100GB', 'disk-100')]
), ['keep' => ['None' => 1, 'Disk 100GB' => 2], 'rename' => [], 'add' => [], 'remove' => []]);

// OVH renames an addon but keeps its planCode: same sub-option, same price.
check('renamed by OVH follows the planCode', ConfigOptions::planDropdown(
    ['Disk 100GB' => 2],
    ['Disk 100GB' => 'disk-100'],
    [$disk('Extra Disk 100 GB', 'disk-100')]
), ['keep' => [], 'rename' => ['Extra Disk 100 GB' => ['id' => 2, 'from' => 'Disk 100GB']], 'add' => [], 'remove' => []]);

// Config rows (datacenters) are identified by ovh_value.
check('datacenter relabel keeps the sub-option', ConfigOptions::planDropdown(
    ['EU-WEST-RBX' => 5],
    ['EU-WEST-RBX' => 'EU-WEST-RBX'],
    [['label' => 'Roubaix, France', 'kind' => 'config', 'ovh_label' => 'vps_datacenter', 'ovh_value' => 'EU-WEST-RBX']]
), ['keep' => [], 'rename' => ['Roubaix, France' => ['id' => 5, 'from' => 'EU-WEST-RBX']], 'add' => [], 'remove' => []]);

// Renamed by hand in WHMCS: no reliable link, so it must be reported.
check('hand-renamed option shows up as add + remove', ConfigOptions::planDropdown(
    ['Disco 100 GB' => 2],
    ['Disk 100GB' => 'disk-100'],
    [$disk('Disk 100GB', 'disk-100')]
), ['keep' => [], 'rename' => [], 'add' => ['Disk 100GB'], 'remove' => ['Disco 100 GB' => 2]]);

check('option gone from the catalog is removed', ConfigOptions::planDropdown(
    ['A' => 1, 'B' => 2],
    ['A' => 'a', 'B' => 'b'],
    [$disk('A', 'a')]
), ['keep' => ['A' => 1], 'rename' => [], 'add' => [], 'remove' => ['B' => 2]]);

// A sub-option still wanted under its own name is never taken over.
check('rename never steals a kept option', ConfigOptions::planDropdown(
    ['A' => 1],
    ['A' => 'x'],
    [$disk('A', 'y'), $disk('B', 'x')]
), ['keep' => ['A' => 1], 'rename' => [], 'add' => ['B'], 'remove' => []]);

done();

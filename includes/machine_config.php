<?php
function machineTypes(): array
{
    return [
        'NORMAL' => ['label' => 'Normal', 'file' => 'machine-report.php', 'target' => 'machine-target.php', 'summary' => 'machine-summary.php'],
        'INTENSIVE' => ['label' => 'Intensive', 'file' => 'machine-report-intensive.php', 'target' => 'machine-target-intensive.php', 'summary' => 'machine-summary-intensive.php'],
        'PANTRY' => ['label' => 'Pantry', 'file' => 'pantry-machine.php', 'target' => 'pantry-machine-target.php', 'summary' => 'pantry-machine-summary.php'],
        'PRT' => ['label' => 'Platform Return', 'file' => 'Platform-Return-Machine.php', 'target' => 'Platform-Return-Machine-target.php', 'summary' => 'Platform-Return-Machine-summary.php'],
        'VB' => ['label' => 'Vande Bharat', 'file' => 'vande-bharat-machine.php', 'target' => 'vande-bharat-machine-target.php', 'summary' => 'vande-bharat-machine-summary.php'],
        'DC' => ['label' => 'Depot Cleaning', 'file' => 'dc-machine.php', 'target' => 'dc-machine-target.php', 'summary' => 'dc-machine-summary.php'],
    ];
}

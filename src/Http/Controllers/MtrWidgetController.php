<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Http\Controllers;

use App\Http\Controllers\Widgets\WidgetController;
use Illuminate\Http\Request;
use Illuminate\View\View;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\SnapshotStore;

/**
 * Native LibreNMS Dashboard Widget ("MTR Worst Paths").
 * Auto-discovered by LibreNMS DashboardController::listWidgets() via the
 * `ajax/dash/mtr-worst-paths` POST route — zero core modifications required.
 */
class MtrWidgetController extends WidgetController
{
    protected string $name = 'mtr-worst-paths';

    protected $defaults = [
        'title' => null,
        'limit' => 8,
    ];

    public function getTitle(): string
    {
        return 'MTR Worst Paths';
    }

    public function getView(Request $request): string|View
    {
        if (! MtrServiceProvider::isEnabled()) {
            return '<div class="text-muted" style="padding:10px;">LibreNMS MTR plugin is disabled.</div>';
        }

        $settings = $this->getSettings();
        $limit = max(3, min(25, (int) ($settings['limit'] ?? 8)));

        $store = new SnapshotStore();
        $latest = $store->listLatestPerDevice(200);
        $sorted = SnapshotStore::sortRows($latest, 'worst_first');

        return view('mtr::widgets.mtr-worst-paths', [
            'rows' => array_slice($sorted, 0, $limit),
            'stats' => $store->stats(),
        ]);
    }
}

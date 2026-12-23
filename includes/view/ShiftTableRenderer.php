<?php

namespace Engelsystem;

use Engelsystem\Models\Shifts\Shift;
use Engelsystem\Models\Shifts\ShiftEntry;
use Illuminate\Support\Collection;

class ShiftTableRenderer
{
    /**
     * @param Shift[]|Collection        $shifts
     * @param array[]                   $needed_angeltypes
     * @param ShiftEntry[][]|Collection $shift_entries
     */
    public function __construct(private $shifts, private $needed_angeltypes, private $shift_entries)
    {
    }

    /**
     * Renders the whole table
     */
    public function render(): string
    {
        if (count($this->shifts) == 0) {
            return info(__('No shifts found.'), true);
        }

        $shiftRenderer = new ShiftTableShiftRenderer();
        $rows = [];
        foreach (collect($this->shifts)->sortBy('start') as $shift) {
            $rows[] = $shiftRenderer->render(
                $shift,
                ShiftCalendarRenderer::addAngelTypesFromEntries($shift, $this->needed_angeltypes[$shift->id]),
                $this->shift_entries[$shift->id],
                auth()->user()
            );
        }

        return div('shift-table table-responsive', [
            table([
                'state'    => __('shifts.table.state'),
                'timeslot' => __('Time and location'),
                'title'    => __('Type and title'),
                'angels'   => __('shifts.table.angels'),
            ], $rows),
        ]);
    }
}

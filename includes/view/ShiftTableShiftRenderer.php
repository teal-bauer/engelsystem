<?php

namespace Engelsystem;

use Engelsystem\Models\AngelType;
use Engelsystem\Models\Shifts\Shift;
use Engelsystem\Models\Shifts\ShiftEntry;
use Engelsystem\Models\User\User;
use Illuminate\Support\Collection;

/**
 * Renders a single shift as a table row for the shift table view
 */
class ShiftTableShiftRenderer extends ShiftCalendarShiftRenderer
{
    /**
     * @param Shift                   $shift The shift to render
     * @param AngelType[]|Collection  $needed_angeltypes
     * @param ShiftEntry[]|Collection $shift_entries
     * @param User                    $user The user who is viewing the shift table
     * @return array
     */
    public function render(Shift $shift, $needed_angeltypes, $shift_entries, $user)
    {
        [$signupState, $angels] = $this->renderShiftNeededAngeltypes(
            $shift,
            $needed_angeltypes,
            $shift_entries,
            $user
        );
        $class = $this->classForSignupState($signupState);
        $endFormat = $shift->start->isSameDay($shift->end) ? __('H:i') : __('general.datetime');

        return [
            'state'    => badge($this->getStateText($class), $class),
            'timeslot' => icon('clock') . $shift->start->format(__('general.datetime'))
                . ' - ' . $shift->end->format($endFormat)
                . '<br>' . location_name_render($shift->location),
            'title'    => '<a href="' . shift_link($shift) . '">' . htmlspecialchars($shift->shiftType->name) . '</a>'
                . ($shift->title ? '<br>' . htmlspecialchars($shift->title) : '')
                . $this->renderTags($shift),
            'angels'   => $angels,
        ];
    }

    private function getStateText(string $class): string
    {
        return match ($class) {
            'primary'   => __('Your shift'),
            'danger'    => __('Help needed'),
            'warning'   => __('shifts.state.not_possible'),
            'success'   => __('Shift is full'),
            'secondary' => __('shifts.state.blocked'),
            default     => '',
        };
    }
}

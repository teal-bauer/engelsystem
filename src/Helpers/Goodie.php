<?php

declare(strict_types=1);

namespace Engelsystem\Helpers;

use Engelsystem\Config\GoodieType;
use Engelsystem\Database\Database;
use Engelsystem\Models\User\User;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\MySqlGrammar;

class Goodie
{
    public static function type(): GoodieType
    {
        return GoodieType::from(config('goodie_type'));
    }

    /**
     * Whether users are asked for consent for mails regarding the goodie
     */
    public static function isMailConsentEnabled(): bool
    {
        return self::type() !== GoodieType::None && config('enable_email_goodie');
    }

    /**
     * Generates the query to sum night shifts
     *
     * Shifts and shift entries must be available via join
     */
    public static function shiftScoreQuery(): Expression
    {
        $nightShifts = config('night_shifts');

        /** @var Database $db */
        $db = app(Database::class);
        $connection = $db->getConnection();

        if (!$connection->getQueryGrammar() instanceof MySqlGrammar) {
            return $connection->raw('0');
        }

        // @codeCoverageIgnoreStart
        // as sqlite does not support TIMESTAMPDIFF

        if (!$nightShifts['enabled']) {
            return $connection->raw(
                /** @lang MySQL */
                'COALESCE(SUM(TIMESTAMPDIFF(MINUTE, shifts.start, shifts.end) * 60), 0)'
            );
        }

        /* @see \Engelsystem\Models\Shifts\Shift::getNightShiftMultiplier to keep them in sync */
        $nightSecondsUntil = sprintf(
            /** @lang MySQL */
            '(DATEDIFF(%%1$s, \'2000-01-01\') * %2$d
                + LEAST(GREATEST(TIME_TO_SEC(TIME(%%1$s)) - %1$d, 0), %2$d))',
            $nightShifts['start'] * 3600,
            ($nightShifts['end'] - $nightShifts['start']) * 3600
        );
        $nightSeconds = sprintf($nightSecondsUntil, 'shifts.end') . ' - ' . sprintf($nightSecondsUntil, 'shifts.start');
        $query = sprintf(
            /** @lang MySQL */
            '
                COALESCE(SUM(
                    CASE WHEN `shift_entries`.`freeloaded_by` IS NULL
                    THEN
                        TIMESTAMPDIFF(MINUTE, shifts.start, shifts.end) * 60
                        + (%1$s) * (%2$F - 1)
                    ELSE
                        TIMESTAMPDIFF(MINUTE, shifts.start, shifts.end) * 60 * -2
                        - (%1$s) * (%2$F - 2)
                    END
                ), 0)
            ',
            $nightSeconds,
            $nightShifts['multiplier']
        );

        return $connection->raw($query);
        // @codeCoverageIgnoreEnd
    }

    public static function worklogScoreQuery(): Expression
    {
        $nightShifts = config('night_shifts');

        /** @var Database $db */
        $db = app(Database::class);
        $connection = $db->getConnection();

        if (!$nightShifts['enabled']) {
            return $connection->raw(
                /** @lang MySQL */
                'COALESCE(SUM(`hours`), 0)'
            );
        }

        return $connection->raw(sprintf(
            /** @lang MySQL */
            'COALESCE(SUM(IF(`night_shift`, `hours` * %d, `hours`)), 0)',
            $nightShifts['multiplier']
        ));
    }

    /**
     * Returns the goodie score (number of hours counted for goodie score)
     * Includes only ended shifts
     */
    public static function userScore(User $user): float
    {
        /** @var Database $db */
        $db = app(Database::class);
        $con = $db->getConnection();

        $state = $con
            ->query()
            ->from('users')
            ->selectRaw(sprintf(
                /** @lang MySQL */
                'ROUND((%s) / 3600, 2) AS `goodie_score`',
                self::shiftScoreQuery()->getValue($con->getQueryGrammar())
            ))
            ->where('users.id', $user->id)
            ->join('shift_entries', 'users.id', 'shift_entries.user_id')
            ->join('shifts', 'shift_entries.shift_id', 'shifts.id')
            ->where('shifts.end', '<', Carbon::now())
            ->groupBy('users.id')
            ->first();

        $shiftHours = 0;
        if ($state) {
            // @codeCoverageIgnoreStart
            $shiftHours = (float) $state->goodie_score;
            // @codeCoverageIgnoreEnd
        }

        $worklogHours = $user->worklogs()
            ->where('worked_at', '<=', Carbon::Now())
            ->selectRaw(sprintf(
                /** @lang MySQL */
                '%s as `total_hours`',
                self::worklogScoreQuery()->getValue($con->getQueryGrammar())
            ))
            ->value('total_hours');

        return $shiftHours + $worklogHours;
    }
}

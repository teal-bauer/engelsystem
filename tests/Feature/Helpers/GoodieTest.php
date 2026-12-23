<?php

declare(strict_types=1);

namespace Engelsystem\Test\Feature\Helpers;

use Engelsystem\Helpers\Carbon;
use Engelsystem\Helpers\Goodie;
use Engelsystem\Models\AngelType;
use Engelsystem\Models\BaseModel;
use Engelsystem\Models\Location;
use Engelsystem\Models\Shifts\Shift;
use Engelsystem\Models\Shifts\ShiftEntry;
use Engelsystem\Models\Shifts\ShiftType;
use Engelsystem\Models\User\User;
use Engelsystem\Models\Worklog;
use Engelsystem\Test\Feature\ApplicationFeatureTestCase;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversMethod(Goodie::class, 'userScore')]
#[CoversMethod(Goodie::class, 'shiftScoreQuery')]
#[CoversMethod(Goodie::class, 'worklogScoreQuery')]
class GoodieTest extends ApplicationFeatureTestCase
{
    /** @var BaseModel[] */
    protected array $createdModels = [];

    /**
     * @return array{0: string, 1: string, 2: bool, 3: float}[]
     */
    public static function nightShiftScoreData(): array
    {
        // Night is from 2 to 6, $start, $end, $freeloaded, $score
        return [
            'starts before night' => ['2020-03-02 1:00', '2020-03-02 4:00', false, 5],
            'only day'            => ['2020-03-02 10:00', '2020-03-02 12:00', false, 2],
            'spans midnight'      => ['2020-03-02 22:00', '2020-03-03 4:00', false, 8],
            'multiple nights'     => ['2020-03-02 0:00', '2020-03-04 0:00', false, 56],
            'freeloaded'          => ['2020-03-02 1:00', '2020-03-02 4:00', true, -6],
        ];
    }

    #[DataProvider('nightShiftScoreData')]
    public function testUserScoreNightShift(string $start, string $end, bool $freeloaded, float $score): void
    {
        $user = new User(['name' => 'gn8', 'email' => 'g@n.8', 'password' => '', 'api_key' => '']);
        $user->save();
        $this->createdModels[] = $user;
        $workLog = new Worklog([
            'user_id' => $user->id,
            'hours' => 3.87,
            'creator_id' => $user->id,
            'description' => '',
            'worked_at' => Carbon::now()->subHour(),
        ]);
        $workLog->save();
        $this->createdModels[] = $workLog;
        $shiftType = new ShiftType([
            'name' => 'Type',
            'description' => '',
        ]);
        $shiftType->save();
        $this->createdModels[] = $shiftType;
        $location = new Location([
            'name' => 'Local',
        ]);
        $location->save();
        $this->createdModels[] = $location;
        $shift = new Shift([
            'title' => 'Shift',
            'start' => Carbon::create($start),
            'end' => Carbon::create($end),
            'shift_type_id' => $shiftType->id,
            'location_id' => $location->id,
            'created_by' => $user->id,
        ]);
        $shift->save();
        $this->createdModels[] = $shift;
        $angelType = new AngelType([
            'name' => 'AngelType',
        ]);
        $angelType->save();
        $this->createdModels[] = $angelType;
        $shiftEntry = new ShiftEntry([
            'user_id' => $user->id,
            'shift_id' => $shift->id,
            'angel_type_id' => $angelType->id,
            'freeloaded_by' => $freeloaded ? $user->id : null,
        ]);
        $shiftEntry->save();
        $this->createdModels[] = $shiftEntry;

        $result = Goodie::userScore($user);

        $this->assertEquals(round(3.87 + $score, 2), round($result, 2));
    }

    private function deleteModels(): void
    {
        foreach ($this->createdModels as $model) {
            $model->delete();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createdModels = [];
        config([
            'night_shifts' => [
                'enabled' => true,
                'start' => 2,
                'end' => 6,
                'multiplier' => 2,
            ],
        ]);
    }

    public function tearDown(): void
    {
        parent::tearDown();
        $this->deleteModels();
    }
}

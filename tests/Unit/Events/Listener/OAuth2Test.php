<?php

declare(strict_types=1);

namespace Engelsystem\Test\Unit\Events\Listener;

use Engelsystem\Config\Config;
use Engelsystem\Events\Listener\OAuth2;
use Engelsystem\Events\OAuth2Event as OAuth2Event;
use Engelsystem\Helpers\Authenticator;
use Engelsystem\Models\AngelType;
use Engelsystem\Models\Group;
use Engelsystem\Models\User\User;
use Engelsystem\Models\UserAngelType;
use Engelsystem\Test\Unit\HasDatabase;
use Engelsystem\Test\Unit\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Psr\Log\Test\TestLogger;

#[CoversMethod(OAuth2::class, 'login')]
#[CoversMethod(OAuth2::class, 'syncTeams')]
#[CoversMethod(OAuth2::class, 'syncUserGroups')]
#[CoversMethod(OAuth2::class, '__construct')]
#[CoversMethod(OAuth2::class, 'getSsoTeams')]
#[AllowMockObjectsWithoutExpectations]
class OAuth2Test extends TestCase
{
    use HasDatabase;

    /** @var AngelType[] */
    protected array $angelTypes;

    protected Authenticator|MockObject $auth;

    protected Config $config;

    protected TestLogger $log;

    protected User $user;

    public function testLogin(): void
    {
        $this->setExpects($this->auth, 'user', null, $this->user);

        $instance = new OAuth2($this->config, $this->log, $this->auth);
        $instance->login(new OAuth2Event(
            'oauth2.login',
            'test-provider',
            collect(['groups_key' => ['/test', '/lorem']])
        ));

        $user = User::find(1);
        $userAngelTypes = $user->userAngelTypes;
        $this->assertCount(2, $userAngelTypes);
        $this->assertTrue($this->log->hasInfoRecords());

        /** @var AngelType $test */
        $test = $userAngelTypes->where('pivot.angel_type_id', 21)->first();
        $this->assertNotNull($test);
        $this->assertFalse($test->pivot->supporter);
        $this->assertNull($test->pivot->confirm_user_id);
        $this->assertTrue($this->log->hasInfoThatContains('Added to angel type'));

        /** @var AngelType $lorem */
        $lorem = $userAngelTypes->where('pivot.angel_type_id', 42)->first();
        $this->assertNotNull($lorem);
        $this->assertTrue($lorem->pivot->supporter);
        $this->assertEquals($user->id, $lorem->pivot->confirm_user_id);
    }

    public function testLoginMultipleTeams(): void
    {
        $this->setExpects($this->auth, 'user', null, $this->user);

        $instance = new OAuth2($this->config, $this->log, $this->auth);
        $instance->login(new OAuth2Event(
            'oauth2.login',
            'test-provider',
            collect(['groups_key' => ['/test', '/multiple']])
        ));

        $userAngelTypes = $this->user->userAngelTypes()->get();
        $this->assertEqualsCanonicalizing([21, 42], $userAngelTypes->pluck('id')->all());
        $this->assertTrue($userAngelTypes->find(42)->pivot->supporter);
    }

    public function testLoginNoProvider(): void
    {
        $this->setExpects($this->auth, 'user', null, $this->user);

        $instance = new OAuth2($this->config, $this->log, $this->auth);
        $instance->login(new OAuth2Event(
            'oauth2.login',
            'unavailable-provider',
            collect(['foo' => 'bar'])
        ));
    }

    public function testLoginNoMatchingGroups(): void
    {
        $this->setExpects($this->auth, 'user', null, $this->user);

        $instance = new OAuth2($this->config, $this->log, $this->auth);
        $instance->login(new OAuth2Event(
            'oauth2.login',
            'test-provider',
            collect(['groups_key' => ['/notMatching']]),
        ));
    }

    public function testLoginNoChanges(): void
    {
        $this->setExpects($this->auth, 'user', null, $this->user);
        $this->user->userAngelTypes()->attach($this->angelTypes['test']);
        $this->user->userAngelTypes()->attach(
            $this->angelTypes['lorem'],
            ['supporter' => true, 'confirm_user_id' => $this->user->id]
        );

        $instance = new OAuth2($this->config, $this->log, $this->auth);
        $instance->login(new OAuth2Event(
            'oauth2.login',
            'test-provider',
            collect(['groups_key' => ['/test', '/lorem']]),
        ));

        /** @var UserAngelType $test */
        $test = UserAngelType::find(1);
        $this->assertFalse($test->supporter);
        $this->assertNull($test->confirm_user_id);

        /** @var UserAngelType $test */
        $lorem = UserAngelType::find(2);
        $this->assertTrue($lorem->supporter);
        $this->assertEquals($this->user->id, $lorem->confirm_user_id);

        $this->assertEmpty($this->log->records);
    }

    public function testLoginChangeSupport(): void
    {
        $this->setExpects($this->auth, 'user', null, $this->user);
        $this->user->userAngelTypes()->attach($this->angelTypes['test']);
        $this->user->userAngelTypes()->attach($this->angelTypes['lorem']);

        $instance = new OAuth2($this->config, $this->log, $this->auth);
        $instance->login(new OAuth2Event(
            'oauth2.login',
            'test-provider',
            collect(['groups_key' => ['/lorem', '/test']]),
        ));

        /** @var UserAngelType $userAngelType */
        $userAngelType = UserAngelType::find(2);
        $this->assertTrue($userAngelType->supporter);
        $this->assertEquals($this->user->id, $userAngelType->confirm_user_id);

        $this->assertTrue($this->log->hasInfoThatContains('supporter'));
        $this->assertTrue($this->log->hasInfoThatContains('confirmed'));
    }

    /**
     * Mapping: /one => 101, /many => [101, 102, 103], 103 is the default group and 104 is not mapped
     *
     * @return array<string, array{array<string, mixed>, int[], int[]}> Userdata, groups before, groups after
     */
    public static function syncUserGroupsProvider(): array
    {
        return [
            'add one'                      => [['groups_key' => ['/one']], [103], [101, 103]],
            'single group as string'       => [['groups_key' => '/one'], [103], [101, 103]],
            'add multiple'                 => [['groups_key' => ['/many']], [103], [101, 102, 103]],
            'overlapping groups'           => [['groups_key' => ['/one', '/many']], [101], [101, 102, 103]],
            'remove not granted'           => [['groups_key' => ['/one']], [101, 102, 103], [101, 103]],
            'keep default and not mapped'  => [['groups_key' => ['/other']], [101, 102, 103, 104], [103, 104]],
            'remove when in no groups'     => [['groups_key' => []], [102, 103], [103]],
            'keep without any information' => [['foo' => 'bar'], [102, 103], [102, 103]],
        ];
    }

    #[DataProvider('syncUserGroupsProvider')]
    public function testLoginSyncUserGroups(array $userdata, array $before, array $after): void
    {
        foreach ([101, 102, 103, 104] as $id) {
            Group::factory()->create(['id' => $id]);
        }
        $this->user->groups()->attach($before);
        $this->config->set('oauth', ['test-provider' => [
            'groups' => 'groups_key',
            'user_groups' => ['/one' => 101, '/many' => [101, 102, 103]],
        ]]);
        $this->setExpects($this->auth, 'user', null, $this->user);
        $this->setExpects($this->auth, 'getDefaultRole', null, 103, $this->any());

        $instance = new OAuth2($this->config, $this->log, $this->auth);
        $instance->login(new OAuth2Event('oauth2.login', 'test-provider', collect($userdata)));

        $this->assertEqualsCanonicalizing($after, $this->user->groups()->pluck('groups.id')->all());
        $this->assertSame($before !== $after, $this->log->hasInfoThatContains('Updated groups'));
        $this->assertSame(!isset($userdata['groups_key']), $this->log->hasWarningThatContains('Not updating groups'));
    }

    public function testGetSsoTeamsNotConfigured(): void
    {
        $instance = new OAuth2($this->config, $this->log, $this->auth);

        $teams = $instance->getSsoTeams('NotExistentProvider');
        $this->assertEquals([], $teams);
    }

    public function testGetSsoTeams(): void
    {
        $instance = new OAuth2($this->config, $this->log, $this->auth);

        $teams = $instance->getSsoTeams('test-provider');
        $this->assertEquals([
            '/test' => [['id' => 21, 'supporter' => false]],
            '/lorem' => [['id' => 42, 'supporter' => true]],
            '/multiple' => [['id' => 21, 'supporter' => false], ['id' => 42, 'supporter' => true]],
        ], $teams);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->initDatabase();

        $this->config = new Config(['oauth' => [
            'test-provider' => [
                'groups' => 'groups_key',
                'teams' => [
                    '/test' => 21,
                    '/lorem' => ['id' => 42, 'supporter' => true],
                    '/multiple' => [21, ['id' => 42, 'supporter' => true]],
                ],
            ],
        ]]);
        $this->app->instance(Config::class, $this->config);

        $this->log = new TestLogger();
        $this->app->instance(LoggerInterface::class, $this->log);

        $this->auth = $this->createMock(Authenticator::class);

        /** @var User $user */
        $user = User::factory()->create();
        $this->user = $user;

        /** @var AngelType $angelType1 */
        $angelType1 = AngelType::factory()->create(['id' => 21, 'name' => 'Test Name']);
        $this->angelTypes['test'] = $angelType1;

        /** @var AngelType $angelType2 */
        $angelType2 = AngelType::factory()->create(['id' => 42, 'name' => 'Lorem Name']);
        $this->angelTypes['lorem'] = $angelType2;
    }
}

<?php

declare(strict_types=1);

namespace Engelsystem\Events\Listener;

use Engelsystem\Config\Config;
use Engelsystem\Events\OAuth2Event;
use Engelsystem\Helpers\Authenticator;
use Engelsystem\Models\AngelType;
use Engelsystem\Models\User\User;
use Illuminate\Support\Arr;
use Psr\Log\LoggerInterface;

class OAuth2
{
    protected array $config;

    public function __construct(Config $config, protected LoggerInterface $log, protected Authenticator $auth)
    {
        $this->config = $config->get('oauth');
    }

    public function login(OAuth2Event $event): void
    {
        $provider = $event->providerName;
        $user = $this->auth->user();
        $ssoTeams = $this->getSsoTeams($provider);
        $groupsKey = ($this->config[$provider] ?? [])['groups'] ?? 'groups';
        $userGroups = $event->userdata->get($groupsKey, []);

        foreach ($userGroups as $groupName) {
            if (!isset($ssoTeams[$groupName])) {
                continue;
            }

            foreach ($ssoTeams[$groupName] as $ssoTeam) {
                $this->syncTeams($provider, $user, $ssoTeam);
            }
        }
    }

    /**
     * @return array<string, array<array{id: int, supporter: bool}>> Teams by SSO group name
     */
    public function getSsoTeams(string $provider): array
    {
        $config = $this->config[$provider] ?? [];

        $teams = [];
        foreach ($config['teams'] ?? [] as $ssoName => $conf) {
            $ssoTeams = is_array($conf) && array_is_list($conf) ? $conf : [$conf];

            foreach ($ssoTeams as $ssoTeam) {
                $ssoTeam = Arr::wrap($ssoTeam);
                $teams[$ssoName][] = [
                    'id' => $ssoTeam['id'] ?? $ssoTeam[0],
                    'supporter' => $ssoTeam['supporter'] ?? false,
                ];
            }
        }

        return $teams;
    }

    protected function syncTeams(string $providerName, User $user, array $ssoTeam): void
    {
        $angelType = AngelType::find($ssoTeam['id']);
        // Not using the loaded relation as multiple groups can map to the same team
        /** @var AngelType|null $userAngeltype */
        $userAngeltype = $user->userAngelTypes()->find($ssoTeam['id']);
        $supporter = $ssoTeam['supporter'];
        $confirmed = $supporter ? $user->id : null;

        if (!$userAngeltype) {
            $this->log->info(
                'SSO {provider}: Added to angel type {angeltype}, confirmed: {confirmed}, supporter: {supporter}',
                [
                    'provider'  => $providerName,
                    'angeltype' => $angelType->name,
                    'confirmed' => $confirmed ? 'yes' : 'no',
                    'supporter' => $supporter ? 'yes' : 'no',
                ]
            );

            $user->userAngelTypes()->attach($angelType, ['supporter' => $supporter, 'confirm_user_id' => $confirmed]);

            return;
        }

        if (!$supporter) {
            return;
        }

        if ($userAngeltype->pivot->supporter != $supporter) {
            $userAngeltype->pivot->supporter = $supporter;
            $userAngeltype->pivot->save();

            $this->log->info(
                'SSO {provider}: Set supporter state for angeltype {angeltype}',
                [
                    'provider'  => $providerName,
                    'angeltype' => $userAngeltype->pivot->angelType->name,
                ]
            );
        }

        if (!$userAngeltype->pivot->confirm_user_id) {
            $userAngeltype->pivot->confirmUser()->associate($user);
            $userAngeltype->pivot->save();
            $this->log->info(
                'SSO {provider}: Set confirmed state for angeltype {angeltype}',
                [
                    'provider'  => $providerName,
                    'angeltype' => $userAngeltype->pivot->angelType->name,
                ]
            );
        }
    }
}

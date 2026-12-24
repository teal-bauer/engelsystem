<?php

declare(strict_types=1);

namespace Engelsystem\Events\Listener;

use Engelsystem\Config\Config;
use Engelsystem\Events\OAuth2Event;
use Engelsystem\Helpers\Authenticator;
use Engelsystem\Models\AngelType;
use Engelsystem\Models\Group;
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
        $userGroups = $event->userdata->get($groupsKey);
        $userGroups = is_null($userGroups) ? null : Arr::wrap($userGroups);

        $this->syncUserGroups($provider, $user, $userGroups);

        foreach ($userGroups ?? [] as $groupName) {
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

    /**
     * User groups mapped by more than one provider: The provider of the last login decides about the membership
     *
     * @return int[]
     */
    public function getSharedUserGroups(): array
    {
        return collect($this->config)
            ->flatMap(fn($config) => array_unique(Arr::flatten($config['user_groups'] ?? [])))
            ->duplicates()
            ->unique()
            ->diff([$this->auth->getDefaultRole()])
            ->values()
            ->all();
    }

    /**
     * Makes the memberships of all groups mentioned in the mapping match the SSO groups, other groups are not changed
     */
    protected function syncUserGroups(string $providerName, User $user, ?array $ssoGroups): void
    {
        $mapping = array_map(Arr::wrap(...), $this->config[$providerName]['user_groups'] ?? []);
        if (!$mapping) {
            return;
        }

        if (is_null($ssoGroups)) {
            $this->log->warning(
                'SSO {provider}: Not updating groups of {user}, provider did not send any group information',
                ['provider' => $providerName, 'user' => $user->name]
            );
            return;
        }

        $granted = Arr::flatten(Arr::only($mapping, $ssoGroups));
        $revoked = array_diff(Arr::flatten($mapping), $granted, [$this->auth->getDefaultRole()]);

        $added = Group::whereIn('id', $granted)->whereNotIn('id', $user->groups()->pluck('groups.id'))->get();
        $removed = $user->groups()->whereIn('groups.id', $revoked)->get();
        if ($added->isEmpty() && $removed->isEmpty()) {
            return;
        }

        $user->groups()->attach($added);
        $user->groups()->detach($removed);

        $this->log->info(
            'SSO {provider}: Updated groups of {user}, added: {added}, removed: {removed}',
            [
                'provider' => $providerName,
                'user'     => sprintf('%s (%u)', $user->name, $user->id),
                'added'    => $added->implode('name', ', ') ?: '-',
                'removed'  => $removed->implode('name', ', ') ?: '-',
            ]
        );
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

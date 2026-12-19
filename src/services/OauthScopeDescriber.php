<?php

namespace skeeks\cms\oauth2\services;

/**
 * Turns a list of scopes into what a person reads on the consent screen and
 * in the profile: groups of data areas, each with the actions asked for it.
 * Presentation only; scopes are validated elsewhere.
 */
class OauthScopeDescriber
{
    const ACTION_READ = 'read';

    /** Actions in the order they are shown; an unknown action is shown by its name. */
    const ACTIONS = [
        'read'      => 'просмотр',
        'write'     => 'изменение',
        'send'      => 'отправка сообщений',
        'mail_send' => 'отправка писем',
    ];

    const OTHER_GROUP = 'Прочее';

    /** @var array `'<scope without action>' => ['group' => ..., 'title' => ...]` */
    protected $labels;

    public function __construct(array $labels = [])
    {
        $this->labels = $labels;
    }

    /**
     * @return array[] `[['title' => group, 'items' => [['title' => ..., 'actions' => [['code' => 'read', 'title' => 'просмотр', 'changes' => false], ...]], ...]], ...]`
     */
    public function describe(array $scopes): array
    {
        $areas = [];
        foreach ($scopes as $scope) {
            $scope = (string)$scope;
            if ($scope === '') {
                continue;
            }
            $position = strrpos($scope, '.');
            $area = $position === false ? $scope : substr($scope, 0, $position);
            $action = $position === false ? '' : substr($scope, $position + 1);
            if (!isset($this->labels[$area]) || ($action !== '' && !isset(self::ACTIONS[$action]))) {
                // Not described: shown as it is, never hidden or guessed.
                $area = $scope;
                $action = '';
            }
            $areas[$area][$action] = true;
        }

        $groups = [];
        foreach ($areas as $area => $actions) {
            $label = $this->labels[$area] ?? null;
            $group = $label ? (string)($label['group'] ?? self::OTHER_GROUP) : self::OTHER_GROUP;
            $items = [];
            foreach (self::ACTIONS as $code => $title) {
                if (isset($actions[$code])) {
                    $items[] = ['code' => $code, 'title' => $title, 'changes' => $code !== self::ACTION_READ];
                }
            }
            $groups[$group][] = [
                'title'   => $label ? (string)($label['title'] ?? $area) : $area,
                'actions' => $items,
            ];
        }

        $result = [];
        foreach ($this->groupOrder(array_keys($groups)) as $group) {
            $result[] = ['title' => $group, 'items' => $groups[$group]];
        }
        return $result;
    }

    /** How many areas may be read and how many changed (anything but reading). */
    public function summary(array $scopes): array
    {
        $read = $changes = 0;
        foreach ($this->describe($scopes) as $group) {
            foreach ($group['items'] as $item) {
                $itemChanges = !$item['actions'];
                foreach ($item['actions'] as $action) {
                    $itemChanges = $itemChanges || $action['changes'];
                }
                $itemChanges ? $changes++ : $read++;
            }
        }
        return ['read_only' => $read, 'changes' => $changes, 'total' => $read + $changes];
    }

    protected function groupOrder(array $groups): array
    {
        $order = [];
        foreach ($this->labels as $label) {
            $order[(string)($label['group'] ?? self::OTHER_GROUP)] = true;
        }
        $known = array_values(array_intersect(array_keys($order), $groups));
        $unknown = array_values(array_diff($groups, $known, [self::OTHER_GROUP]));
        $result = array_merge($known, $unknown);
        if (in_array(self::OTHER_GROUP, $groups, true) && !in_array(self::OTHER_GROUP, $result, true)) {
            $result[] = self::OTHER_GROUP;
        }
        return $result;
    }
}

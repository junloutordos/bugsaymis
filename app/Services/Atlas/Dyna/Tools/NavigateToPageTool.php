<?php

namespace App\Services\Atlas\Dyna\Tools;

use App\Models\User;
use App\Services\Atlas\Dyna\DynaRouteGuard;
use App\Services\HelpCenterService;

/** Opens an Atlas page for the user. Changes nothing; the page enforces its own access. */
class NavigateToPageTool implements DynaTool
{
    public function __construct(
        private readonly DynaRouteGuard $guard,
        private readonly HelpCenterService $help,
    ) {}

    public function name(): string { return 'navigate_to_page'; }

    public function description(): string
    {
        return 'Opens an Atlas page for the user, given its route name (for example hr.leave.index). ALWAYS use it, instead of '
             . 'writing a link yourself, when the user asks to open, go to, take me to or show a page ("open my leave applications page"). '
             . 'If you do not know the route name, call search_help first and take it from the article\'s link, then call this tool. Take the route name from a help article\'s link or from the '
             . 'page context; never guess. Only pages the user\'s role can open work.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'required' => ['route'],
            'properties' => [
                'route' => ['type' => 'string', 'description' => 'The Laravel route name of the page.'],
            ],
        ];
    }

    public function execute(User $user, array $input): array
    {
        $name = trim((string) ($input['route'] ?? ''));
        $check = $this->guard->check($user, $name);

        if (! $check['ok']) {
            return ['error' => $check['error']];
        }

        $hit = $this->help->forRoute($name);
        $article = $hit ? $this->help->find($hit['slug']) : null;

        return ['navigate' => ['url' => $check['url'], 'label' => $article['title'] ?? ucfirst(str_replace(['.', '-', '_'], ' ', $name))]];
    }
}

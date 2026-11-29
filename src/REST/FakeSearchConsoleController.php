<?php

declare(strict_types=1);

namespace AIForge\REST;

use AIForge\Demo\FakeSearchConsole;
use AIForge\DevMode;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

class FakeSearchConsoleController extends WP_REST_Controller
{
    protected $namespace = 'aiforge-dev/v1';
    protected $rest_base = 'fake-search-console';

    public function register_routes(): void
    {
        register_rest_route($this->namespace, '/' . $this->rest_base, [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => $this->get(...),
                'permission_callback' => $this->permissionsCheck(...),
            ],
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => $this->update(...),
                'permission_callback' => $this->permissionsCheck(...),
                'args' => [
                    'enabled' => [
                        'type' => 'boolean',
                        'required' => true,
                    ],
                ],
            ],
        ]);
    }

    /** Only an administrator who turned dev mode on. */
    public function permissionsCheck(): bool
    {
        return current_user_can('manage_options') && DevMode::isEnabled();
    }

    public function get(): WP_REST_Response
    {
        return new WP_REST_Response(['success' => true, 'data' => ['enabled' => FakeSearchConsole::isEnabled()]]);
    }

    /**
     * Switching either way starts a sync, so the screens follow at once.
     */
    public function update(WP_REST_Request $request): WP_REST_Response
    {
        FakeSearchConsole::setEnabled((bool) $request->get_param('enabled'));

        $sync = 'unavailable';
        $core = \AIForge\Core::getInstance();
        if ($core !== null && method_exists($core, 'getSearchConsoleSync')) {
            $sync = $core->getSearchConsoleSync()->start(true);
        }

        return new WP_REST_Response([
            'success' => true,
            'data' => ['enabled' => FakeSearchConsole::isEnabled(), 'sync' => $sync],
        ]);
    }
}

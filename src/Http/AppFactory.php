<?php

declare(strict_types=1);

namespace ReBuji\Http;

use Psr\Container\ContainerInterface;
use ReBuji\Admin\DatabaseUpdateController;
use ReBuji\Admin\PendingMigrationsGate;
use ReBuji\Announcements\AnnouncementsController;
use ReBuji\Announcements\AnnouncementSendController;
use ReBuji\Announcements\AnnouncementTemplatesController;
use ReBuji\Auth\AdminsController;
use ReBuji\Auth\AuthMiddleware;
use ReBuji\Auth\LoginController;
use ReBuji\Employees\EmployeeCsvController;
use ReBuji\Employees\EmployeesController;
use ReBuji\HomeController;
use ReBuji\Install\InstallController;
use ReBuji\Install\ProbeController;
use ReBuji\Monitor\FeedNoticeController;
use ReBuji\Monitor\StatusController;
use ReBuji\Monitor\StatusTokenController;
use ReBuji\MoreController;
use ReBuji\Quakes\ContactsController;
use ReBuji\Quakes\DrillsController;
use ReBuji\Quakes\EarthquakesController;
use ReBuji\Replies\UnmatchedController;
use ReBuji\Settings\SettingsController;
use Slim\App;
use Slim\Factory\AppFactory as SlimAppFactory;
use Slim\Interfaces\RouteCollectorProxyInterface;

/**
 * @author shimomo
 */
final class AppFactory
{
    /**
     * @return App<ContainerInterface>
     */
    public static function create(ContainerInterface $container): App
    {
        $app = SlimAppFactory::createFromContainer($container);
        $url = $container->get(Url::class);
        assert($url instanceof Url);
        $app->setBasePath($url->basePath());

        self::routes($app, $container);

        // Added last runs first: https → headers → errors → routing → installed gate → CSRF. Routing comes before the
        // gate, so an unknown path is a 404 even before setup; the exposure check relies on it when only public/ is
        // served. The headers wrap the error handling, so error pages carry them too.
        $gate = $container->get(InstalledGate::class);
        $errorHandler = $container->get(ErrorHandler::class);
        $https = $container->get(ProxiedHttps::class);
        assert($gate instanceof InstalledGate && $errorHandler instanceof ErrorHandler && $https instanceof ProxiedHttps);

        $app->add(new CsrfMiddleware($container, $url));
        $app->add($gate);
        $app->addRoutingMiddleware();
        $errors = $app->addErrorMiddleware(false, false, false);
        $errors->setDefaultErrorHandler($errorHandler);
        $app->add(new SecurityHeaders());
        // First of all, so everything after it sees the scheme the browser used.
        $app->add($https);

        return $app;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    public static function routes(App $app, ContainerInterface $container): void
    {
        $app->get('/login', [LoginController::class, 'show']);
        $app->post('/login', [LoginController::class, 'login']);
        $app->post('/logout', [LoginController::class, 'logout']);

        // Added by class name, so they are built (and touch the database) only when a protected route runs. Added last
        // runs first: login, then the pending-migrations gate.
        $app->group('', function (RouteCollectorProxyInterface $group): void {
            $group->get('/', [HomeController::class, 'show']);
            $group->get('/more', [MoreController::class, 'show']);
            $group->post('/settings/status-token', [StatusTokenController::class, 'regenerate']);
            $group->get('/admin/database', [DatabaseUpdateController::class, 'show']);
            $group->post('/admin/database', [DatabaseUpdateController::class, 'apply']);
            $group->get('/employees', [EmployeesController::class, 'index']);
            $group->get('/employees/new', [EmployeesController::class, 'create']);
            $group->get('/employees/export', [EmployeeCsvController::class, 'export']);
            $group->get('/employees/import', [EmployeeCsvController::class, 'show']);
            $group->post('/employees/import', [EmployeeCsvController::class, 'import']);
            $group->get('/employees/cities.csv', [EmployeeCsvController::class, 'cities']);
            $group->post('/employees', [EmployeesController::class, 'store']);
            $group->get('/employees/{id:[0-9]+}', [EmployeesController::class, 'edit']);
            $group->post('/employees/{id:[0-9]+}', [EmployeesController::class, 'update']);
            $group->post('/employees/{id:[0-9]+}/delete', [EmployeesController::class, 'delete']);
            $group->get('/admins', [AdminsController::class, 'index']);
            $group->post('/admins', [AdminsController::class, 'store']);
            $group->post('/admins/{id:[0-9]+}/delete', [AdminsController::class, 'delete']);
            $group->get('/earthquakes', [EarthquakesController::class, 'index']);
            $group->get('/earthquakes/{id:[0-9]+}', [EarthquakesController::class, 'show']);
            $group->post('/earthquakes/{id:[0-9]+}/release', [EarthquakesController::class, 'release']);
            $group->post('/earthquakes/{id:[0-9]+}/dismiss', [EarthquakesController::class, 'dismiss']);
            $group->post('/earthquakes/{id:[0-9]+}/delete', [EarthquakesController::class, 'delete']);
            $group->post('/contacts/{id:[0-9]+}/check', [ContactsController::class, 'check']);
            $group->get('/contacts/{id:[0-9]+}/proxy', [ContactsController::class, 'proxyForm']);
            $group->post('/contacts/{id:[0-9]+}/proxy', [ContactsController::class, 'proxy']);
            $group->get('/mail/unmatched', [UnmatchedController::class, 'index']);
            $group->post('/mail/unmatched/delete', [UnmatchedController::class, 'deleteSelected']);
            $group->post('/mail/unmatched/{id:[0-9]+}/delete', [UnmatchedController::class, 'delete']);
            $group->get('/drills/new', [DrillsController::class, 'create']);
            $group->post('/drills', [DrillsController::class, 'store']);
            $group->get('/announcements/new', [AnnouncementSendController::class, 'create']);
            $group->post('/announcements/new', [AnnouncementSendController::class, 'back']);
            $group->post('/announcements/confirm', [AnnouncementSendController::class, 'confirm']);
            $group->post('/announcements', [AnnouncementSendController::class, 'store']);
            $group->get('/announcements', [AnnouncementsController::class, 'index']);
            $group->get('/announcements/{id:[0-9]+}', [AnnouncementsController::class, 'show']);
            $group->post('/announcements/{id:[0-9]+}/delete', [AnnouncementsController::class, 'delete']);
            $group->get('/announcements/templates', [AnnouncementTemplatesController::class, 'index']);
            $group->get('/announcements/templates/new', [AnnouncementTemplatesController::class, 'create']);
            $group->post('/announcements/templates', [AnnouncementTemplatesController::class, 'store']);
            $group->get('/announcements/templates/{id:[0-9]+}', [AnnouncementTemplatesController::class, 'edit']);
            $group->post('/announcements/templates/{id:[0-9]+}', [AnnouncementTemplatesController::class, 'update']);
            $group->post('/announcements/templates/{id:[0-9]+}/delete', [AnnouncementTemplatesController::class, 'delete']);
            $group->post('/feed/acknowledge', [FeedNoticeController::class, 'acknowledge']);
            $group->get('/settings', [SettingsController::class, 'show']);
            $group->post('/settings', [SettingsController::class, 'save']);
            $group->post('/settings/test-mail', [SettingsController::class, 'testMail']);
            $group->post('/settings/test-imap', [SettingsController::class, 'testImap']);
        })->add(PendingMigrationsGate::class)->add(AuthMiddleware::class);

        $app->get('/status/{token}', [StatusController::class, 'show']);

        $app->get('/install', [InstallController::class, 'index']);
        $app->get('/install/probe/{nonce}', [ProbeController::class, 'show']);
        $app->get('/install/{step}', [InstallController::class, 'show']);
        $app->post('/install/{step}', [InstallController::class, 'submit']);
    }
}

<?php

declare(strict_types=1);

namespace Mitalteli\Webtrees\Util\EventReminders;

use Fig\Http\Message\StatusCodeInterface;
use Fisharebest\Webtrees\I18N;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

require_once __DIR__ . '/MitalteliRemindersCompat.php';

/**
 * The self-test page of the administrator: a discreet link at the bottom of the module's preferences
 * leads here; the page lists the tests and runs all of them or one by one (each in its own request).
 *
 * Module actions "Tests" (GET: the page; POST: run one test and answer with JSON). Administrators
 * only. The test code is loaded only when this page or a run is asked for. Must stay PHP 7.4 code.
 */
trait MitalteliRemindersSelfTests
{
    /** Module action "Tests", GET: the list with its buttons. */
    public function getTestsAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireReminderAdmin();

        // Admin pages use the core layout; theme overrides of the public layout expect $tree
        $this->layout = 'layouts/administration';
        require_once __DIR__ . '/Tests/MitalteliRemindersTestRunner.php';

        $groups = [];

        foreach (MitalteliRemindersTestRunner::GROUPS as $key => $label) {
            $groups[$key] = I18N::translate($label);
        }

        return $this->viewResponse($this->name() . '::admin-tests', [
            'title'    => $this->title() . ' — ' . I18N::translate('Self-tests'),
            'groups'   => $groups,
            'tests'    => MitalteliRemindersTestRunner::catalog(),
            'run_url'  => $this->moduleUrl('Tests'),
            'back_url' => $this->getConfigLink(),
        ]);
    }

    /** Module action "Tests", POST: run the test "test" and answer {id, status, message, ms}. */
    public function postTestsAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->requireReminderAdmin();
        require_once __DIR__ . '/Tests/MitalteliRemindersTestRunner.php';

        $body = MitalteliRemindersCompat::body($request);
        $id   = is_string($body['test'] ?? null) ? $body['test'] : '';

        if (preg_match('/\A[a-z0-9.-]{1,80}\z/', $id) !== 1) {
            return response(['id' => '', 'status' => 'fail', 'message' => 'Bad test id', 'ms' => 0], StatusCodeInterface::STATUS_BAD_REQUEST)
                ->withHeader('cache-control', 'no-store');
        }

        return response(MitalteliRemindersTestRunner::run($this, $id))->withHeader('cache-control', 'no-store');
    }
}

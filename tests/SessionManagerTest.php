<?php

/**
 * Inane: Session
 *
 * A lightweight, secure and extensible PHP session handling library.
 *
 * $Id$
 *
 * $Date$
 *
 * PHP version 8.5
 *
 * @author   Philip Michael Raab <philip@cathedral.co.za>
 * @package  inanepain\session
 * @category session
 *
 * @license  UNLICENSE
 * @license  https://unlicense.org/UNLICENSE UNLICENSE
 */

declare(strict_types = 1);

namespace Inane\Session\Tests;

use Inane\Session\SessionManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function headers_sent;

#[CoversClass(SessionManager::class)]
final class SessionManagerTest extends TestCase {
    protected function setUp(): void {
        // Ensure a fresh session per test
        if (!headers_sent()) {
            // If a PHP session is already active, destroy it via the manager
            try {
                // Destroy only if already initialised; ignore otherwise
                $ref = new \ReflectionClass(SessionManager::class);
                $prop = $ref->getProperty('initialised');
                if ($prop->getValue() === true) {
                    SessionManager::destroy();
                }
            } catch (\Throwable) {
                // ignore
            }
        }
        SessionManager::init();
        SessionManager::namespace('default');
    }

    protected function tearDown(): void {
        try {
            SessionManager::destroy();
        } catch (\Throwable) {
            // ignore
        }
    }

    public function testInitAndSetGetHasDelete(): void {
        $this->assertSame('default', SessionManager::currentNamespace());

        SessionManager::set('key', 'value');
        $this->assertTrue(SessionManager::has('key'));
        $this->assertSame('value', SessionManager::get('key'));
        $this->assertSame('fallback', SessionManager::get('missing', 'fallback'));

        SessionManager::delete('key');
        $this->assertFalse(SessionManager::has('key'));
    }

    public function testNamespaceIsolation(): void {
        SessionManager::namespace('alpha');
        SessionManager::set('k', 'A');

        SessionManager::namespace('beta');
        $this->assertFalse(SessionManager::has('k'));
        SessionManager::set('k', 'B');

        SessionManager::namespace('alpha');
        $this->assertSame('A', SessionManager::get('k'));

        SessionManager::namespace('beta');
        $this->assertSame('B', SessionManager::get('k'));
    }

    public function testFlashLifecycle(): void {
        // Set flash and read back
        SessionManager::flash('notice', 'saved');
        $this->assertTrue(SessionManager::hasFlash('notice'));
        $this->assertSame('saved', SessionManager::getFlash('notice'));

        // Flash should be gone after retrieval
        $this->assertFalse(SessionManager::hasFlash('notice'));
        $this->assertSame('x', SessionManager::getFlash('notice', 'x'));
    }

    public function testFlashSurvivesOneRequest(): void {
        SessionManager::flash('notice', 'saved');

        $this->nextRequest();
        $this->assertSame('saved', SessionManager::getFlash('notice'));

        $this->nextRequest();
        $this->assertFalse(SessionManager::hasFlash('notice'));
    }

    public function testUnreadFlashExpires(): void {
        SessionManager::flash('notice', 'saved');
        SessionManager::flash('again', 'first');

        $this->nextRequest();
        SessionManager::flash('again', 'second');

        $this->nextRequest();
        $this->assertFalse(SessionManager::hasFlash('notice'));
        $this->assertSame('second', SessionManager::getFlash('again'));
    }

    public function testIdleSessionTimesOutAndStaysUsable(): void {
        SessionManager::set('user', 'sam');
        $id = SessionManager::id();

        $this->idle(3600);
        $this->nextRequest();

        $this->assertFalse(SessionManager::has('user'));
        $this->assertNotSame($id, SessionManager::id());

        SessionManager::set('user', 'alex');
        $this->assertSame('alex', SessionManager::get('user'));
    }

    public function testActiveSessionDoesNotTimeOut(): void {
        SessionManager::set('user', 'sam');

        $this->idle(900);
        $this->nextRequest();

        $this->assertSame('sam', SessionManager::get('user'));
    }

    public function testEnableRememberMeSetsCookieLifetime(): void {
        SessionManager::set('user', 'sam');

        SessionManager::enableRememberMe(86400);

        $this->assertTrue(SessionManager::isRememberMe());
        $this->assertSame(86400, session_get_cookie_params()['lifetime']);
        $this->assertSame('86400', ini_get('session.gc_maxlifetime'));
        $this->assertSame('sam', SessionManager::get('user'));
    }

    public function testRememberMeLastsIntoLaterRequests(): void {
        SessionManager::set('user', 'sam');
        SessionManager::enableRememberMe(86400);

        $this->idle(3600);
        $this->nextRequest();

        $this->assertSame(86400, session_get_cookie_params()['lifetime']);
        $this->assertSame('sam', SessionManager::get('user'));
    }

    public function testRememberMeExpiresAfterItsLifetime(): void {
        SessionManager::set('user', 'sam');
        SessionManager::enableRememberMe(86400);

        $this->idle(90000);
        $this->nextRequest();

        $this->assertFalse(SessionManager::has('user'));
        $this->assertFalse(SessionManager::isRememberMe());
    }

    public function testRememberMeOptionAppliesToExistingSession(): void {
        SessionManager::set('user', 'sam');
        $id = SessionManager::id();

        $this->nextRequest(['remember_me' => true]);
        $this->assertNotSame($id, SessionManager::id());

        $this->idle(3600);
        $this->nextRequest();

        $this->assertSame(2592000, session_get_cookie_params()['lifetime']);
        $this->assertSame('sam', SessionManager::get('user'));
    }

    /**
     * Ages the session, as if no request had been made for a while.
     *
     * @param int $seconds Idle time.
     */
    private function idle(int $seconds): void {
        $_SESSION['default']['__last_activity__'] = time() - $seconds;
        $_SESSION['default']['__last_regen__'] = time() - $seconds;
    }

    /**
     * Initialises the manager again, as a new request would.
     *
     * @param array<string, mixed> $options Session options.
     */
    private function nextRequest(array $options = []): void {
        session_write_close();
        new \ReflectionClass(SessionManager::class)->getProperty('initialised')->setValue(null, false);
        SessionManager::init($options);
    }

    public function testClearAndAll(): void {
        SessionManager::set('a', 1);
        SessionManager::set('b', 2);
        $all = SessionManager::all();
        $this->assertArrayHasKey('a', $all);
        $this->assertArrayHasKey('b', $all);

        SessionManager::clear();
        $this->assertSame([], SessionManager::all());
    }

    public function testRegenerateIdChanges(): void {
        $id1 = SessionManager::id();
        $this->assertNotSame('', $id1);

        // Force regenerate
        $method = (new \ReflectionClass(SessionManager::class))->getMethod('regenerate');
        $method->invoke(null, true);

        $id2 = SessionManager::id();
        $this->assertNotSame($id1, $id2);
    }
}

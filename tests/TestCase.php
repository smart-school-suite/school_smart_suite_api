<?php

namespace Tests;

use App\Models\Schooladmin;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Gate;

abstract class TestCase extends BaseTestCase
{
    /**
     * Most feature tests are about what an endpoint does, not who may call
     * it, and sign in as an administrator with no roles. Unless a test sets
     * this to true, every school administrator passes permission checks, as
     * a super admin does in production.
     *
     * Tests of who may do what (tests/Feature/Authorization) set it to true
     * and seed the permissions and roles they need.
     */
    protected bool $enforcePermissions = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (!$this->enforcePermissions) {
            Gate::before(fn ($user) => $user instanceof Schooladmin ? true : null);
        }
    }
}

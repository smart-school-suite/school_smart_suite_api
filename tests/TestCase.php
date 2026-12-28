<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Concerns\InsertsTeachers;

abstract class TestCase extends BaseTestCase
{
    use InsertsTeachers;
    //
}

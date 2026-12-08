<?php

declare(strict_types=1);

namespace NuraBiz\SiteContent\Tests;

use NuraBiz\SiteContent\Kernel;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase as BaseWebTestCase;

abstract class WebTestCase extends BaseWebTestCase
{
    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }
}

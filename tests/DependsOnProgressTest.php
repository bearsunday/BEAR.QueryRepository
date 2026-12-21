<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\DependsOnProgress;
use PHPUnit\Framework\TestCase;

class DependsOnProgressTest extends TestCase
{
    public function testWhatALiveAncestorHasInProgressIsReadPastAnEndedOne(): void
    {
        $grandparent = new DependsOnProgress(null);
        $parent = new DependsOnProgress($grandparent);
        $child = new DependsOnProgress($parent);
        $grandparent->inProgress['running'] = true;

        $parent->end();

        $this->assertTrue($child->inProgressOf('running'));
        $this->assertNull($child->inProgressOf('other'));
    }
}

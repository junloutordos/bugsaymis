<?php

namespace Tests\Feature\Delegation;

use Tests\TestCase;

class DelegationConfigTest extends TestCase
{
    public function test_no_honoured_flow_is_also_listed_as_non_delegable(): void
    {
        $this->assertSame([], array_values(array_intersect(config('delegation.honoured_types'), config('delegation.non_delegable'))));
    }

    public function test_every_honoured_flow_has_a_plain_language_label(): void
    {
        foreach (config('delegation.honoured_types') as $type) {
            $this->assertNotEmpty(config("delegation.type_labels.{$type}"), "{$type} has no label for the Delegation page");
        }
    }
}

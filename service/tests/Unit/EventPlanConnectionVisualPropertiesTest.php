<?php

namespace Tests\Unit;

use NewSolari\EventPlanning\Models\EventPlanConnection;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A plan connection's visual_properties (appended to every connection the API answers): its style,
 * path, colour, arrow and sides as stored, and its thickness as a number (the column is decimal(?,1),
 * which the model reads as text: "2.5").
 */
class EventPlanConnectionVisualPropertiesTest extends TestCase
{
    #[Test]
    public function test_the_visual_properties_are_the_stored_ones_with_a_numeric_thickness(): void
    {
        $connection = (new EventPlanConnection)->forceFill([
            'style' => 'dashed', 'path_type' => 'straight', 'color' => '#ef4444', 'thickness' => 2.5,
            'arrow_type' => 'both', 'from_side' => 'top', 'to_side' => 'bottom',
        ]);

        $this->assertSame([
            'style' => 'dashed', 'path_type' => 'straight', 'color' => '#ef4444', 'thickness' => 2.5,
            'arrow_type' => 'both', 'from_side' => 'top', 'to_side' => 'bottom',
        ], $connection->visual_properties);
        $this->assertSame($connection->visual_properties, $connection->toArray()['visual_properties']);
    }
}

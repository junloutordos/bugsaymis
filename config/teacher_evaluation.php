<?php

return [
    'min_respondents_for_comments' => 5,
    'low_rating_threshold' => 4.00,
    'scale' => [
        ['score' => 5, 'label' => 'Outstanding', 'hint' => 'Demonstrates the identified quality at all relevant instances'],
        ['score' => 4, 'label' => 'Very Satisfactory', 'hint' => 'Demonstrates the identified quality most of the time whenever relevant'],
        ['score' => 3, 'label' => 'Satisfactory', 'hint' => 'Occasionally demonstrates the identified quality'],
        ['score' => 2, 'label' => 'Fair', 'hint' => 'Highly inconsistent in demonstrating the identified quality'],
        ['score' => 1, 'label' => 'Poor', 'hint' => 'Rarely demonstrates the identified quality'],
    ],
];

<?php

/** SWR-2026-0078: Student Evaluation of ALP Adviser Performance (BOT Resolution No. 2025-06-163; SAM 6.0). */
return [
    'instrument_version' => '1',

    // Advisers see written comments only when at least this many students answered.
    'min_respondents_for_comments' => 5,

    'intro' => 'In accordance with BOT Resolution No. 2025-06-163 and the PSHSS Alternative Learning Program (ALP) Manual (SAM 6.0), this semestral evaluation seeks to assess the effectiveness of ALP advisers in facilitating meaningful and skill-based learning experiences.',

    'request' => 'As an ALP member, you are requested to evaluate your adviser objectively, honestly, and responsibly based on your actual learning experiences during the semester. Your responses will serve as valuable inputs for enhancing adviser performance and continuously improving the implementation of the Alternative Learning Program.',

    'privacy' => 'In compliance with Republic Act No. 10173, otherwise known as the Data Privacy Act of 2012, all information collected through this evaluation shall be treated with utmost confidentiality and used exclusively for adviser performance assessment and program improvement. Access to individual responses shall be restricted to authorized personnel, and results shall be reported in aggregate form, with due protection of respondents’ identities and personal information.',

    'scale' => [
        ['score' => 5, 'label' => 'Always', 'hint' => 'Consistently demonstrates the identified quality at all relevant instances'],
        ['score' => 4, 'label' => 'Often', 'hint' => 'Demonstrates the identified quality at most relevant instances'],
        ['score' => 3, 'label' => 'Sometimes', 'hint' => 'Demonstrates the identified quality at some relevant instances'],
        ['score' => 2, 'label' => 'Seldom', 'hint' => 'Demonstrates the identified quality at few relevant instances'],
        ['score' => 1, 'label' => 'Rarely', 'hint' => 'Demonstrates the identified quality at very few relevant instances'],
    ],

    // Item-to-dimension grouping proposed to the requester; the draft names the four dimensions but not their items.
    'dimensions' => [
        'instruction' => ['title' => 'Instructional facilitation and skill development', 'items' => [2, 3, 5, 6, 7, 10]],
        'engagement' => ['title' => 'Student engagement and participation', 'items' => [1, 4, 11, 12, 13, 14]],
        'assessment' => ['title' => 'Learning assessment and feedback', 'items' => [8, 9, 17]],
        'environment' => ['title' => 'Learning environment and management', 'items' => [15, 16, 18, 19, 20]],
    ],

    'items' => [
        1 => 'The adviser motivates and appreciates students.',
        2 => 'The adviser skillfully presents innovative and unique activities to develop skills.',
        3 => 'The adviser expertly demonstrates skill-based activities.',
        4 => 'The adviser fairly provides each one opportunities to develop skills, based on the club objectives.',
        5 => 'The adviser confidently answers questions and clarifications about the skill-based activities.',
        6 => 'The adviser presents activities that are new, interesting, and challenging.',
        7 => 'The adviser provides step-by-step demonstration of the activities.',
        8 => 'The adviser creates opportunities for students to show learnings from the presented activities.',
        9 => 'The adviser fairly checks student learnings every after the activity.',
        10 => 'The adviser presents adequate materials and activities.',
        11 => 'The adviser provides students the opportunity to present and contribute ideas and suggestions for the club’s activities.',
        12 => 'The adviser generously gives appreciation when students have given contribution and best participation.',
        13 => 'The adviser encourages students to take the lead in the discussion and in performance participation.',
        14 => 'The adviser designs club activities that provide wide participation of the members.',
        15 => 'The adviser creates a club meeting atmosphere that is highly conducive to learning.',
        16 => 'The adviser tactfully imposes discipline and order.',
        17 => 'The adviser generously provides feedback to students to improve their skills or activity performance participation.',
        18 => 'The adviser punctually comes to the meeting on time and observes time use effectively.',
        19 => 'The adviser manages the club meetings positively with thoughtful behavior toward the students, in words and actions.',
        20 => 'The adviser models to students neatness in appearance, time efficiency, and resources savings.',
    ],

    'questions' => [
        'strengths' => 'Identify the strong points of your ALP adviser.',
        'suggestions' => 'What suggestions can you make to improve the handling of the club?',
    ],
];

<?php

namespace App\Services\IHeat;

/**
 * Version 1 of the DOST iHEAT rubric, transcribed from the "Final Merged Hazard
 * Exposure Assessment Tool" workbook (sheets A–E). Weights are whole-number
 * percents that must total 100 (see Scorer::validateWeights). The migration
 * seeds iheat_rubrics v1 from this array; later versions are edited in the app.
 */
class DefaultRubric
{
    public static function get(): array
    {
        return [
            'weights' => [
                'a' => 25,
                'b' => 25,
                'c' => 10,
                'd' => 15,
                'e' => 25,
            ],
            'a' => [
                [
                    'score' => 1,
                    'label' => 'Office or school-based work',
                    'description' => 'Performs primarily administrative, office-based or school-based work with minimal inherent occupational hazards.',
                    'examples' => 'Primarily office work, clerical, HR, finance, planning, legal, administrative support.',
                ],
                [
                    'score' => 2,
                    'label' => 'Office-based, occasional exposure',
                    'description' => 'Performs office-based or school-based work with occasional technical activities or entry into hazardous work areas.',
                    'examples' => 'Office with occasional field visits, occasional laboratory or facility inspection, project monitoring.',
                ],
                [
                    'score' => 3,
                    'label' => 'Supervisory or technical oversight',
                    'description' => 'Performs managerial, supervisory, or technical duties involving oversight, coordination, or periodic participation in operational, laboratory, engineering, or field activities with moderate inherent occupational risk.',
                    'examples' => 'Employees overseeing/ supervising operations and performing research and development activities and/or scientific and technical service',
                ],
                [
                    'score' => 4,
                    'label' => 'Routine technical or field work',
                    'description' => 'Performs routine technical, scientific, engineering, inspection, or field support work involving moderate occupational hazards.',
                    'examples' => 'Technical inspections, engineering maintenance, equipment operation, routine field monitoring, quality assurance.',
                ],
                [
                    'score' => 5,
                    'label' => 'Hazardous operations as part of the job',
                    'description' => 'Performs laboratory, engineering, scientific, technical, field, or emergency response operations involving direct handling of hazardous materials, equipment, agents, or high-risk environments as an inherent part of the job.',
                    'examples' => 'Laboratory work involving hazardous chemicals or infectious agents; hazardous waste operations; infrastructure/site inspections in high-risk environments; field research in remote or hazardous areas; volcanic monitoring; mining operations; emergency or disaster response; work with high-risk laboratory or industrial equipment.',
                ],
            ],
            'b' => [
                [
                    'key' => 'biological',
                    'label' => 'Biological',
                    'levels' => [
                        '1' => 'No biological agents or specimens are present in the work area.',
                        '2' => 'Work involves biological materials with minimal biosafety requirements.',
                        '3' => 'Work involves biological samples or microorganisms requiring standard biosafety practices and containment.',
                        '4' => 'Work involves infectious materials requiring enhanced biosafety controls and restricted handling procedures.',
                        '5' => 'Work involves high-risk biological agents requiring specialized containment, advanced biosafety controls, and highly regulated work practices.',
                    ],
                ],
                [
                    'key' => 'chemical',
                    'label' => 'Chemical',
                    'levels' => [
                        '1' => 'No hazardous chemicals are used or stored in the work area.',
                        '2' => 'Work involves small amounts of chemicals requiring basic safe handling practices.',
                        '3' => 'Work involves hazardous chemicals requiring engineering controls, PPE, and established handling procedures.',
                        '4' => 'Work involves multiple hazardous chemicals or chemicals with complex handling, storage, and waste management requirements.',
                        '5' => 'Work involves highly hazardous chemical processes requiring specialized facilities, advanced engineering controls, and stringent chemical management systems.',
                    ],
                ],
                [
                    'key' => 'physical',
                    'label' => 'Physical',
                    'levels' => [
                        '1' => 'No significant physical hazards are present in the work environment.',
                        '2' => 'Work involves minor physical hazards requiring basic workplace precautions.',
                        '3' => 'Work involves physical hazards that require standard engineering controls, monitoring, or protective equipment.',
                        '4' => 'Work involves multiple or complex physical hazards requiring enhanced workplace controls and continuous monitoring.',
                        '5' => 'Work involves highly specialized physical hazards requiring dedicated facilities, specialized equipment, and comprehensive control measures.',
                    ],
                ],
                [
                    'key' => 'radiological',
                    'label' => 'Radiological',
                    'levels' => [
                        '1' => 'No radiation sources are present in the work area.',
                        '2' => 'Work involves low-level radiation sources with basic radiation safety requirements.',
                        '3' => 'Work involves radiation-producing equipment or radioactive materials requiring routine radiation protection measures.',
                        '4' => 'Work involves radiation sources requiring controlled access, continuous monitoring, and specialized radiation safety procedures.',
                        '5' => 'Work involves high-level radiation facilities or specialized radioactive materials requiring advanced radiation protection programs and regulatory controls.',
                    ],
                ],
                [
                    'key' => 'mechanical_electrical',
                    'label' => 'Mechanical / Electrical',
                    'levels' => [
                        '1' => 'Work uses standard office equipment with minimal mechanical or electrical hazards.',
                        '2' => 'Work involves equipment requiring basic operational safety practices.',
                        '3' => 'Work involves machinery, powered equipment, or electrical systems requiring specialized operating procedures and preventive maintenance.',
                        '4' => 'Work involves complex mechanical or electrical systems requiring enhanced safety controls, lockout/tagout procedures, or specialized training.',
                        '5' => 'Work involves high-energy or highly specialized mechanical and electrical systems requiring comprehensive engineering controls and strict operational protocols.',
                    ],
                ],
                [
                    'key' => 'environmental',
                    'label' => 'Environmental',
                    'levels' => [
                        '1' => 'Work is performed in a controlled indoor environment with no significant environmental hazards.',
                        '2' => 'Work involves environmental conditions requiring basic workplace precautions.',
                        '3' => 'Work involves environmental conditions requiring monitoring and standard environmental controls.',
                        '4' => 'Work involves challenging environmental conditions requiring enhanced planning, specialized equipment, and additional workplace controls.',
                        '5' => 'Work is performed in highly complex environments requiring comprehensive environmental risk management, specialized equipment, and extensive operational controls.',
                    ],
                ],
                [
                    'key' => 'disaster_emergency',
                    'label' => 'Disaster / Emergency Operations',
                    'levels' => [
                        '1' => 'Work has no direct involvement in emergency or disaster operations.',
                        '2' => 'Work provides support functions with basic emergency preparedness requirements.',
                        '3' => 'Work involves operational activities requiring established emergency response procedures and preparedness measures.',
                        '4' => 'Work involves emergency response operations requiring specialized equipment, coordination, and operational protocols.',
                        '5' => 'Work involves highly specialized emergency or disaster operations requiring advanced preparedness systems, specialized resources, and comprehensive operational management.',
                    ],
                ],
            ],
            'c' => [
                [
                    'score' => 1,
                    'label' => 'Negligible',
                    'description' => 'Exposure is not expected to result in any noticeable injury or adverse health effect, or may cause only temporary discomfort that does not require medical attention.',
                    'interpretation' => 'Little to no impact on health or ability to perform work.',
                ],
                [
                    'score' => 2,
                    'label' => 'Minor',
                    'description' => 'Exposure may result in a minor injury or mild health effect that requires only basic first aid or simple treatment, with complete recovery expected.',
                    'interpretation' => 'Minimal impact on health with no lasting effects.',
                ],
                [
                    'score' => 3,
                    'label' => 'Moderate',
                    'description' => 'Exposure may result in an injury or illness requiring professional medical treatment or temporary work restriction, with recovery expected.',
                    'interpretation' => 'Noticeable health impact that may temporarily affect work capability.',
                ],
                [
                    'score' => 4,
                    'label' => 'Major',
                    'description' => 'Exposure may result in serious injury or illness requiring hospitalization, prolonged treatment, or extended recovery, and may cause lasting impairment.',
                    'interpretation' => 'Significant impact on health with possible long-term effects on work or daily activities.',
                ],
                [
                    'score' => 5,
                    'label' => 'Critical',
                    'description' => 'Exposure may result in permanent disability, irreversible health effects, multiple serious injuries, or death.',
                    'interpretation' => 'Extremely severe impact on health with permanent or fatal consequences.',
                ],
            ],
            'd' => [
                [
                    'score' => 1,
                    'label' => 'Excellent controls',
                    'description' => 'Engineering and administrative controls are comprehensive, functioning effectively, and regularly maintained. Appropriate PPE is readily available and consistently used. Personnel are competent, workplace conditions are routinely monitored, and emergency preparedness measures are well established and regularly tested. Residual risk is minimal.',
                ],
                [
                    'score' => 2,
                    'label' => 'Good',
                    'description' => 'Most engineering and administrative controls are effectively implemented. PPE, training, monitoring, and emergency preparedness are generally adequate, with only minor gaps that do not significantly increase residual risk.',
                ],
                [
                    'score' => 3,
                    'label' => 'Adequate',
                    'description' => 'Essential safety controls are in place but may not be consistently implemented or maintained. Some deficiencies exist in engineering controls, procedures, PPE compliance, training, monitoring, or emergency preparedness, resulting in a moderate level of residual risk.',
                ],
                [
                    'score' => 4,
                    'label' => 'Limited',
                    'description' => 'Safety controls are insufficient or inconsistently applied. Significant gaps exist in engineering controls, administrative procedures, PPE availability or compliance, personnel training, monitoring, or emergency preparedness. Limited access to ambulances, hospitals, and other emergency medical services further contributes to high residual risk.',
                ],
                [
                    'score' => 5,
                    'label' => 'Minimal controls',
                    'description' => 'Few or no effective safety controls are implemented. Engineering and administrative controls are inadequate or absent, PPE is unavailable or not used, training and monitoring are lacking, and emergency preparedness is insufficient, resulting in a very high level of residual risk.',
                ],
            ],
            'd_controls' => [
                [
                    'label' => 'Engineering Controls',
                    'description' => 'Physical or engineered measures that eliminate or reduce hazards at the source (e.g., biosafety cabinets, fume hoods, machine guards, ventilation systems, shielding, interlocks).',
                ],
                [
                    'label' => 'Administrative Controls',
                    'description' => 'Policies, procedures, work instructions, scheduling, supervision, permit-to-work systems, and other management practices that reduce exposure.',
                ],
                [
                    'label' => 'Personal Protective Equipment (PPE)',
                    'description' => 'Availability, suitability, proper use, maintenance, and replacement of protective equipment such as gloves, respirators, laboratory coats, face shields, and safety footwear.',
                ],
                [
                    'label' => 'Training and Competency',
                    'description' => 'Adequacy and frequency of occupational safety, biosafety, chemical safety, equipment operation, and emergency response training.',
                ],
                [
                    'label' => 'Monitoring and Inspection',
                    'description' => 'Regular workplace inspections, environmental monitoring, equipment calibration, exposure monitoring, and corrective action implementation.',
                ],
                [
                    'label' => 'Emergency Preparedness',
                    'description' => 'Availability and effectiveness of emergency response plans, spill kits, eyewash stations, fire protection systems, evacuation procedures, first aid, and emergency drills.',
                ],
            ],
            'e' => [
                [
                    'key' => 'deployment',
                    'label' => 'Deployment conditions',
                    'points' => 2,
                    'items' => [
                        [
                            'key' => 'emergency_deployment',
                            'label' => 'Emergency Deployment',
                            'definition' => 'Temporary assignment to respond to urgent incidents requiring immediate scientific, technical, engineering, or operational support.',
                            'examples' => 'Deployment to investigate a chemical spill, provide technical assistance during an industrial accident, emergency laboratory testing, emergency equipment repair, or emergency field validation.',
                        ],
                        [
                            'key' => 'disaster_response',
                            'label' => 'Disaster Response / Recovery',
                            'definition' => 'Assignment to disaster-affected areas to conduct scientific assessment, technical support, damage assessment, rehabilitation, or recovery activities.',
                            'examples' => 'Post-earthquake structural assessment, post-typhoon technology deployment, volcanic eruption assessment, flood damage assessment, restoration of laboratory facilities after disasters.',
                        ],
                        [
                            'key' => 'epidemic_response',
                            'label' => 'Epidemic / Pandemic response',
                            'definition' => 'Assignment to support disease outbreak surveillance, laboratory testing, diagnostics, epidemiological investigation, or public health emergency response.',
                            'examples' => 'COVID-19 laboratory testing, dengue outbreak investigation, avian influenza surveillance, laboratory confirmation of infectious diseases, public health emergency laboratory support.',
                        ],
                    ],
                ],
                [
                    'key' => 'location',
                    'label' => 'Location conditions',
                    'points' => 1,
                    'items' => [
                        [
                            'key' => 'gida',
                            'label' => 'GIDA Assignment',
                            'definition' => 'Assignment to a Geographically Isolated and Disadvantaged Area (GIDA) with limited transportation, communication, healthcare, or infrastructure.',
                            'examples' => 'Technology deployment in remote municipalities, community-based technology transfer projects, field validation in isolated barangays, rural S&T extension activities.',
                        ],
                        [
                            'key' => 'remote_island',
                            'label' => 'Remote Island Assignment',
                            'definition' => 'Assignment requiring travel to island locations with limited accessibility and logistical support.',
                            'examples' => 'Seaweed technology projects, fisheries and marine resource assessment, coastal technology deployment, island-based laboratory sampling, renewable energy demonstration projects.',
                        ],
                        [
                            'key' => 'strife_areas',
                            'label' => 'Embattled or strife-torn areas',
                            'definition' => 'Assignment to areas with peace and order concerns officially identified by competent government authorities.',
                            'examples' => 'Technology deployment or field validation in conflict-affected communities, emergency scientific assessment in security-sensitive areas, humanitarian technical assistance.',
                        ],
                        [
                            'key' => 'state_of_calamity',
                            'label' => 'State of Calamity',
                            'definition' => 'Assignment to an area officially declared under a State of Calamity due to natural or human-induced disasters.',
                            'examples' => 'Post-disaster technology assessment, emergency water quality testing, structural damage assessment, emergency shelter technology deployment, environmental impact assessment after disasters.',
                        ],
                    ],
                ],
                [
                    'key' => 'work',
                    'label' => 'Work conditions',
                    'points' => 1,
                    'items' => [
                        [
                            'key' => 'confined_spaces',
                            'label' => 'Confined Space',
                            'definition' => 'Work performed in enclosed or partially enclosed spaces with restricted entry or exit that may present atmospheric or physical hazards (tanks, silos)',
                            'examples' => 'Inspection of wastewater treatment tanks, underground utility systems, pilot plant vessels, storage tanks, industrial processing equipment.',
                        ],
                        [
                            'key' => 'elevated_work',
                            'label' => 'Elevated Work',
                            'definition' => 'Work performed at heights requiring fall protection or specialized safety measures.',
                            'examples' => 'Installation or maintenance of weather monitoring equipment, inspection of communication towers, rooftop laboratory equipment maintenance, elevated industrial facilities.',
                        ],
                        [
                            'key' => 'night_operations',
                            'label' => 'Night Operations',
                            'definition' => 'Work conducted during nighttime where operational conditions or scientific activities require work beyond normal daylight hours.',
                            'examples' => 'Volcanic monitoring, astronomical observations, overnight laboratory experiments, emergency disaster monitoring, weather observation, continuous pilot plant operations.',
                        ],
                        [
                            'key' => 'adverse_weather',
                            'label' => 'Adverse Weather Conditions',
                            'definition' => 'Work performed under severe weather conditions that increase occupational hazards during official duties.',
                            'examples' => 'Personnel conducting environmental sampling during heavy rainfall, performing post-typhoon damage assessments, maintaining weather monitoring stations during storms, carrying out coastal or marine surveys under rough sea conditions, or conducting volcanic monitoring during ashfall or severe weather.',
                        ],
                    ],
                ],
                [
                    'key' => 'route',
                    'label' => 'Distance / route',
                    'points' => 1,
                    'items' => [
                        [
                            'key' => 'outside_50km',
                            'label' => 'Outside 50 km radius',
                            'definition' => 'Official deployment conducted more than 50 kilometers from the employee\'s permanent duty station to perform scientific, technical, engineering, inspection, monitoring, or emergency response activities.',
                            'examples' => 'Field validation of technologies, environmental sampling, laboratory sample collection, calibration services, technology transfer, technical inspections, disaster assessment, R&D field experiments, monitoring stations.',
                        ],
                        [
                            'key' => 'hazardous_route',
                            'label' => 'Hazardous Route Conditions',
                            'definition' => 'Travel through routes or transportation conditions that increase occupational risk during official duties.',
                            'examples' => 'Official travel through mountainous or unpaved roads, flood-prone or landslide-prone areas, river crossings, rough sea travel to island project sites, or other hazardous routes to conduct field sampling, technology deployment, inspections, monitoring, or emergency response activities.',
                        ],
                    ],
                ],
            ],
            'e_bands' => [[0, 1], [2, 2], [4, 3], [6, 4]],
            'e_band_max' => 5,
        ];
    }
}

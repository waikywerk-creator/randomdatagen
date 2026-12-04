<?php

$table = static fn (string $title, string $description, array $keys, array $fields): array => [
    'title' => $title,
    'description' => $description,
    'required' => $keys,
    'columns' => array_fill_keys($keys, 'text') + $fields,
];

$vehicleFields = [
    'merk' => 'text', 'model' => 'text', 'bouwjaar' => 'car_year',
    'brandstof' => 'text', 'kleur' => 'text', 'kilometerstand' => 'car_mileage',
];

return [
    'registraties' => [
        'label' => 'Klanten, auto’s en bronsystemen',
        'description' => 'Elke klant heeft één tot drie auto’s. Alle registraties van een klant verwijzen via de auto’s naar hetzelfde fictieve bronsysteem.',
        'count_label' => 'Aantal klanten',
        'max_count' => 333,
        'joins' => 'Koppel Klanten aan Registraties via klantnummer, Registraties aan Voertuigen via voertuig_id en Voertuigen aan Bronsystemen via bron_id.',
        'tables' => [
            'bronsystemen' => $table('Bronsystemen', 'Fictieve systemen waar de gegevens vandaan komen.', ['bron_id'], [
                'systeemnaam' => 'text', 'omschrijving' => 'text',
            ]),
            'voertuigen' => $table('Voertuigen', 'Eén rij per auto, met een verwijzing naar het bronsysteem.', ['voertuig_id', 'kenteken', 'bron_id'], $vehicleFields),
            'klanten' => $table('Klanten', 'Naam en contactgegevens van elke eigenaar.', ['klantnummer'], [
                'naam' => 'text', 'geboortedatum' => 'date_of_birth', 'email' => 'text', 'telefoon' => 'text',
                'adres' => 'text', 'postcode' => 'text', 'plaats' => 'text',
            ]),
            'registraties' => $table('Registraties', 'Koppelt elke auto aan de klant op wiens naam die staat.', ['registratie_id', 'klantnummer', 'voertuig_id', 'kenteken'], [
                'op_naam_sinds' => 'car_registered_on',
            ]),
        ],
    ],
    'verhuur' => [
        'label' => 'Bedrijven en huurauto’s',
        'description' => 'Bedrijven en auto’s kunnen in meerdere huurcontracten voorkomen. Elk contract bevat de status en verwijst naar de ophaal- en inlevervestiging.',
        'count_label' => 'Aantal huurcontracten',
        'max_count' => 1000,
        'reference_time' => '2026-01-15 12:00:00',
        'joins' => 'Koppel Verhuur aan Bedrijven via bedrijf_id en aan Voertuigen via voertuig_id of kenteken. Beide vestigingsvelden verwijzen naar vestiging_id in Vestigingen.',
        'tables' => [
            'voertuigen' => $table('Voertuigen', 'De auto’s die in de huurcontracten voorkomen.', ['voertuig_id', 'kenteken'], $vehicleFields),
            'bedrijven' => $table('Bedrijven', 'De huurders en hun contactpersonen.', ['bedrijf_id'], [
                'bedrijfsnaam' => 'text', 'rechtsvorm' => 'text', 'contactpersoon' => 'text', 'email' => 'text',
                'telefoon' => 'text', 'adres' => 'text', 'postcode' => 'text', 'plaats' => 'text',
            ]),
            'vestigingen' => $table('Vestigingen', 'Locaties waar de auto’s worden opgehaald of ingeleverd.', ['vestiging_id'], [
                'vestigingsnaam' => 'text', 'plaats' => 'text',
            ]),
            'verhuur' => $table('Verhuur', 'Eén rij per huurcontract met de status en de tijdstippen.', [
                'huur_id', 'bedrijf_id', 'voertuig_id', 'kenteken', 'ophaal_vestiging_id', 'inlever_vestiging_id',
            ], [
                'huurstatus' => 'text', 'starttijd' => 'datetime', 'geplande_eindtijd' => 'datetime', 'werkelijke_eindtijd' => 'datetime',
            ]),
        ],
    ],
];

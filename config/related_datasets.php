<?php

$table = static fn (string $title, string $description, array $keys, array $fields, array $repeated = []): array => [
    'title' => $title,
    'description' => $description,
    'required' => $keys,
    'columns' => array_replace(array_fill_keys($keys, 'text'), $fields) + array_fill_keys($repeated, 'text'),
    'repeated' => $repeated,
];

$vehicleFields = [
    'merk' => 'text', 'model' => 'text', 'bouwjaar' => 'car_year',
    'brandstof' => 'text', 'kleur' => 'text', 'kilometerstand' => 'car_mileage',
];

return [
    'autobedrijf' => [
        'label' => 'Autobedrijf: verkoop, werkplaats en verhuur',
        'description' => 'Volg aanvragen, voorraadauto’s, facturen en directe kosten. Naast de gekozen occasions maakt dit scenario een aparte huurvloot met dezelfde klanten en vestigingen.',
        'count_label' => 'Aantal occasions',
        'max_count' => 150,
        'reference_time' => '2026-07-01 00:00:00',
        'default_period' => 'month',
        'default_period_date' => '2026-06-30',
        'repeated_columns' => true,
        'joins' => 'Koppel op voertuig_id, klantnummer, vestiging_id en bron_id. Gebruik lead_id van lead naar verkooporder. Factuurregels verwijzen via order_id, werkorder_id of huur_id naar precies één transactie.',
        'tables' => [
            'bronsystemen' => $table('Bronsystemen', 'Fictieve systemen voor CRM, dealeradministratie, boekhouding en verhuur.', ['bron_id'], [
                'systeemnaam' => 'text', 'domein' => 'text',
            ]),
            'vestigingen' => $table('Vestigingen', 'Vestigingen voor verkoop, werkplaats en verhuur.', ['vestiging_id'], [
                'vestigingsnaam' => 'text', 'plaats' => 'text',
            ]),
            'klanten' => $table('Klanten', 'Particuliere en zakelijke klanten met hun contactgegevens.', ['klantnummer'], [
                'klantnaam' => 'text', 'klanttype' => 'text', 'contactpersoon' => 'text', 'email' => 'text',
                'telefoon' => 'text', 'postcode' => 'text', 'plaats' => 'text',
            ]),
            'voertuigen' => $table('Voertuigen', 'De occasions en huurauto’s in deze dataset.', ['voertuig_id', 'kenteken', 'vestiging_id', 'bron_id'], [
                'inzet' => 'text', ...$vehicleFields,
            ]),
            'voorraad' => $table('Voorraad', 'Voorraadduur en gebonden inkoopwaarde per occasion op het peilmoment.', ['voorraad_id', 'voertuig_id', 'vestiging_id', 'bron_id'], [
                'voorraadstatus' => 'text', 'inkoopdatum' => 'date', 'voorraad_uit_op' => 'date', 'voorraaddagen' => 'integer',
                'vraagprijs_ex_btw' => 'price', 'inkoopwaarde_ex_btw' => 'price', 'gebonden_inkoopwaarde_ex_btw' => 'price',
            ], ['kenteken', 'merk', 'model', 'vestigingsnaam']),
            'leads' => $table('Leads', 'Herkomst, reactietijd, proefrit, offerte en uitkomst van elke aanvraag.', ['lead_id', 'klantnummer', 'voertuig_id', 'vestiging_id', 'bron_id'], [
                'leadkanaal' => 'text', 'aangemaakt_op' => 'datetime', 'eerste_reactie_op' => 'datetime', 'reactietijd_uren' => 'integer',
                'proefrit_op' => 'datetime', 'offerte_op' => 'datetime', 'leadstatus' => 'text', 'afgesloten_op' => 'datetime',
                'verliesreden' => 'text', 'aangemaakt_in_periode' => 'boolean', 'afgesloten_in_periode' => 'boolean',
            ], ['kenteken', 'merk', 'model', 'klantnaam', 'vestigingsnaam']),
            'verkooporders' => $table('Verkooporders', 'Orders met en zonder lead, met afleverdatum, omzet en directe marge.', [
                'order_id', 'lead_id', 'voorraad_id', 'voertuig_id', 'klantnummer', 'vestiging_id', 'bron_id',
            ], [
                'orderdatum' => 'date', 'orderstatus' => 'text', 'afleverdatum' => 'date', 'orderbedrag_ex_btw' => 'price',
                'omzet_ex_btw' => 'price', 'directe_kosten_ex_btw' => 'price', 'directe_marge_ex_btw' => 'price',
            ], ['kenteken', 'merk', 'model', 'klantnaam', 'vestigingsnaam']),
            'werkorders' => $table('Werkorders', 'Werkplaatsbezoeken, intern werk, verkochte uren en werkplaatsmarge.', [
                'werkorder_id', 'voertuig_id', 'klantnummer', 'vestiging_id', 'bron_id',
            ], [
                'werksoort' => 'text', 'werkorderstatus' => 'text', 'werkplaats_in_op' => 'datetime', 'werkplaats_uit_op' => 'datetime',
                'bestede_uren' => 'decimal', 'verkochte_uren' => 'decimal', 'omzet_ex_btw' => 'price',
                'directe_kosten_ex_btw' => 'price', 'directe_marge_ex_btw' => 'price',
            ], ['kenteken', 'merk', 'model', 'klantnaam', 'vestigingsnaam']),
            'verhuur' => $table('Verhuur', 'Contracten met ophaal- en inlevertijden, verhuurdagen, omzet en directe kosten.', [
                'huur_id', 'voertuig_id', 'klantnummer', 'ophaal_vestiging_id', 'inlever_vestiging_id', 'bron_id',
            ], [
                'huurstatus' => 'text', 'starttijd' => 'datetime', 'geplande_eindtijd' => 'datetime', 'werkelijke_eindtijd' => 'datetime',
                'gebruikte_dagen' => 'integer', 'gefactureerde_dagen' => 'integer', 'dagtarief_ex_btw' => 'price',
                'omzet_ex_btw' => 'price', 'omzet_per_verhuurdag_ex_btw' => 'price',
                'directe_kosten_ex_btw' => 'price', 'directe_marge_ex_btw' => 'price',
            ], ['kenteken', 'merk', 'model', 'klantnaam', 'ophaal_vestigingsnaam', 'inlever_vestigingsnaam']),
            'verhuur_bezetting' => $table('Verhuurbezetting', 'Bezetting per huurauto, voor de week of per maand. Werkplaatsdagen tellen niet mee als beschikbaar.', [
                'voertuig_id', 'vestiging_id', 'bron_id', 'maand', 'periode_vanaf', 'periode_tot_en_met',
            ], [
                'maand' => 'date', 'periode_vanaf' => 'date', 'periode_tot_en_met' => 'date', 'kalenderdagen' => 'integer', 'werkplaatsdagen' => 'integer',
                'beschikbare_dagen' => 'integer', 'verhuurde_dagen' => 'integer', 'bezetting_pct' => 'percentage',
            ], ['kenteken', 'merk', 'model', 'vestigingsnaam']),
            'factuurregels' => $table('Factuurregels', 'Netto bedragen per regel voor auto’s, korting, werkplaats en verhuur.', [
                'factuurregel_id', 'factuur_id', 'order_id', 'werkorder_id', 'huur_id', 'voertuig_id', 'klantnummer', 'vestiging_id', 'bron_id',
            ], [
                'factuurdatum' => 'date', 'in_periode' => 'boolean', 'omzetstroom' => 'text', 'regelsoort' => 'text', 'bedrag_ex_btw' => 'price',
            ], ['kenteken', 'klantnaam', 'vestigingsnaam']),
            'voertuigkosten' => $table('Voertuigkosten', 'Inkoop, voorbereiding, onderdelen, arbeid en kosten voor de huurvloot, per kostenregel.', [
                'kosten_id', 'voorraad_id', 'werkorder_id', 'huur_id', 'voertuig_id', 'vestiging_id', 'bron_id',
            ], [
                'kostendatum' => 'date', 'in_periode' => 'boolean', 'kostenstroom' => 'text', 'kostensoort' => 'text', 'bedrag_ex_btw' => 'price',
            ], ['kenteken', 'merk', 'model', 'vestigingsnaam']),
        ],
    ],
    'registraties' => [
        'label' => 'Klanten, auto’s en bronsystemen',
        'description' => 'Elke klant heeft één tot drie auto’s. Alle registraties van een klant verwijzen via de auto’s naar hetzelfde fictieve bronsysteem.',
        'count_label' => 'Aantal klanten',
        'max_count' => 333,
        'repeated_columns' => true,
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
            ], ['klantnaam', 'merk', 'model']),
        ],
    ],
    'verhuur' => [
        'label' => 'Bedrijven en huurauto’s',
        'description' => 'Bedrijven en auto’s kunnen in meerdere huurcontracten voorkomen. Elk contract bevat de status en verwijst naar de ophaal- en inlevervestiging.',
        'count_label' => 'Aantal huurcontracten',
        'max_count' => 1000,
        'reference_time' => '2026-01-15 12:00:00',
        'repeated_columns' => true,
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
            ], ['bedrijfsnaam', 'contactpersoon', 'merk', 'model', 'ophaal_vestigingsnaam', 'inlever_vestigingsnaam']),
        ],
    ],
];

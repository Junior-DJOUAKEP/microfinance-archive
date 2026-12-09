<?php
/** Liste des pays (nationalités) — ordre alphabétique français. */
const COUNTRIES = [
    'Afghanistan', 'Afrique du Sud', 'Albanie', 'Algérie', 'Allemagne', 'Andorre', 'Angola', 'Antigua-et-Barbuda',
    'Arabie saoudite', 'Argentine', 'Arménie', 'Australie', 'Autriche', 'Azerbaïdjan', 'Bahamas', 'Bahreïn',
    'Bangladesh', 'Barbade', 'Belgique', 'Belize', 'Bénin', 'Bhoutan', 'Biélorussie', 'Birmanie (Myanmar)',
    'Bolivie', 'Bosnie-Herzégovine', 'Botswana', 'Brésil', 'Brunei', 'Bulgarie', 'Burkina Faso', 'Burundi',
    'Cambodge', 'Cameroun', 'Canada', 'Cap-Vert', 'Centrafrique', 'Chili', 'Chine', 'Chypre', 'Colombie',
    'Comores', 'Congo (Brazzaville)', 'Congo (RD)', 'Corée du Nord', 'Corée du Sud', 'Costa Rica',
    "Côte d'Ivoire", 'Croatie', 'Cuba', 'Danemark', 'Djibouti', 'Dominique', 'Égypte', 'Émirats arabes unis',
    'Équateur', 'Érythrée', 'Espagne', 'Estonie', 'Eswatini', 'États-Unis', 'Éthiopie', 'Fidji', 'Finlande',
    'France', 'Gabon', 'Gambie', 'Géorgie', 'Ghana', 'Grèce', 'Grenade', 'Guatemala', 'Guinée',
    'Guinée équatoriale', 'Guinée-Bissau', 'Guyana', 'Haïti', 'Honduras', 'Hongrie', 'Îles Marshall',
    'Îles Salomon', 'Inde', 'Indonésie', 'Irak', 'Iran', 'Irlande', 'Islande', 'Israël', 'Italie', 'Jamaïque',
    'Japon', 'Jordanie', 'Kazakhstan', 'Kenya', 'Kirghizistan', 'Kiribati', 'Kosovo', 'Koweït', 'Laos',
    'Lesotho', 'Lettonie', 'Liban', 'Liberia', 'Libye', 'Liechtenstein', 'Lituanie', 'Luxembourg',
    'Macédoine du Nord', 'Madagascar', 'Malaisie', 'Malawi', 'Maldives', 'Mali', 'Malte', 'Maroc', 'Maurice',
    'Mauritanie', 'Mexique', 'Micronésie', 'Moldavie', 'Monaco', 'Mongolie', 'Monténégro', 'Mozambique',
    'Namibie', 'Nauru', 'Népal', 'Nicaragua', 'Niger', 'Nigeria', 'Norvège', 'Nouvelle-Zélande', 'Oman',
    'Ouganda', 'Ouzbékistan', 'Pakistan', 'Palaos', 'Palestine', 'Panama', 'Papouasie-Nouvelle-Guinée',
    'Paraguay', 'Pays-Bas', 'Pérou', 'Philippines', 'Pologne', 'Portugal', 'Qatar', 'République dominicaine',
    'République tchèque', 'Roumanie', 'Royaume-Uni', 'Russie', 'Rwanda', 'Saint-Christophe-et-Niévès',
    'Saint-Marin', 'Saint-Vincent-et-les-Grenadines', 'Sainte-Lucie', 'Salvador', 'Samoa', 'Sao Tomé-et-Principe',
    'Sénégal', 'Serbie', 'Seychelles', 'Sierra Leone', 'Singapour', 'Slovaquie', 'Slovénie', 'Somalie',
    'Soudan', 'Soudan du Sud', 'Sri Lanka', 'Suède', 'Suisse', 'Suriname', 'Syrie', 'Tadjikistan', 'Taïwan',
    'Tanzanie', 'Tchad', 'Thaïlande', 'Timor oriental', 'Togo', 'Tonga', 'Trinité-et-Tobago', 'Tunisie',
    'Turkménistan', 'Turquie', 'Tuvalu', 'Ukraine', 'Uruguay', 'Vanuatu', 'Vatican', 'Venezuela', 'Viêt Nam',
    'Yémen', 'Zambie', 'Zimbabwe',
];

/** Retrouve le pays officiel à partir d'une saisie libre (import). */
function match_country(?string $v): ?string
{
    $n = normalize_txt($v);
    if ($n === '') {
        return null;
    }
    static $map = null;
    if ($map === null) {
        foreach (COUNTRIES as $c) {
            $map[normalize_txt($c)] = $c;
        }
        // nationalités / variantes courantes
        $aliases = [
            'camerounais' => 'Cameroun', 'camerounaise' => 'Cameroun', 'cameroon' => 'Cameroun', 'cameroonian' => 'Cameroun', 'cmr' => 'Cameroun', 'cm' => 'Cameroun',
            'francais' => 'France', 'francaise' => 'France', 'gabonais' => 'Gabon', 'gabonaise' => 'Gabon', 'tchadien' => 'Tchad', 'tchadienne' => 'Tchad',
            'nigerian' => 'Nigeria', 'nigeriane' => 'Nigeria', 'nigerien' => 'Niger', 'nigerienne' => 'Niger', 'centrafricain' => 'Centrafrique', 'centrafricaine' => 'Centrafrique',
            'congolais' => 'Congo (Brazzaville)', 'congolaise' => 'Congo (Brazzaville)', 'equato-guineen' => 'Guinée équatoriale', 'ivoirien' => "Côte d'Ivoire", 'ivoirienne' => "Côte d'Ivoire",
            'senegalais' => 'Sénégal', 'senegalaise' => 'Sénégal', 'malien' => 'Mali', 'malienne' => 'Mali', 'beninois' => 'Bénin', 'beninoise' => 'Bénin', 'togolais' => 'Togo', 'togolaise' => 'Togo',
            'usa' => 'États-Unis', 'americain' => 'États-Unis', 'americaine' => 'États-Unis', 'uk' => 'Royaume-Uni', 'anglais' => 'Royaume-Uni', 'chinois' => 'Chine', 'chinoise' => 'Chine',
            'rdc' => 'Congo (RD)', 'centrafrique' => 'Centrafrique', 'rca' => 'Centrafrique', 'ghaneen' => 'Ghana', 'ghaneenne' => 'Ghana',
        ];
        foreach ($aliases as $k => $c) {
            $map[$k] = $c;
        }
    }
    return $map[$n] ?? null;
}

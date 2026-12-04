<?php

use communication\template\Template;
use communication\template\TemplatePart;

$template_definitions = [
    [
        'code'        => 'ownership_transfer_settlement_seller_correspondence',
        'description' => "Régularisation comptable d'une mutation - email au cédant",
        'subject'     => 'Régularisation comptable de votre mutation',
        'body'        => '<p>Veuillez trouver en annexe la régularisation comptable établie à la suite de votre mutation.</p>'
    ],
    [
        'code'        => 'ownership_transfer_settlement_buyer_correspondence',
        'description' => "Régularisation comptable d'une acquisition - email à l'acquéreur",
        'subject'     => 'Régularisation comptable de votre acquisition',
        'body'        => '<p>Veuillez trouver en annexe la régularisation comptable établie à la suite de votre acquisition.</p>'
    ]
];

$variables = '["firstname", "lastname", "condo", "settlement", "date"]';

foreach($template_definitions as $template_definition) {
    $template = Template::search([
            ['code', '=', $template_definition['code']],
            ['category_id', '=', 5],
            ['type_id', '=', 1]
        ])
        ->read(['id'])
        ->first();

    if(!$template) {
        $template = Template::create([
                'code'        => $template_definition['code'],
                'description' => $template_definition['description'],
                'category_id' => 5,
                'type_id'     => 1
            ])
            ->read(['id'])
            ->first();
    }

    foreach(['subject', 'body'] as $part_name) {
        $template_part = TemplatePart::search([
                ['template_id', '=', $template['id']],
                ['name', '=', $part_name]
            ])
            ->read(['id'])
            ->first();

        if($template_part) {
            continue;
        }

        TemplatePart::create([
            'name'        => $part_name,
            'value'       => $template_definition[$part_name],
            'template_id' => $template['id'],
            'variables'   => $variables
        ]);
    }
}

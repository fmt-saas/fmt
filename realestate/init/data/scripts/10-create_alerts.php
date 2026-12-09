<?php

use core\alert\MessageModel;

$message_model = MessageModel::search([
        ['name', '=', 'realestate.funding.payment_reminder.outdated_bank_statements']
    ])
    ->read(['id'])
    ->first();

if(!$message_model) {
    $message_model = MessageModel::create([
            'name'          => 'realestate.funding.payment_reminder.outdated_bank_statements',
            'type'          => 'accounting',
            'label'         => 'Bank statements are outdated',
            'description'   => 'At least one active condominium bank account has no bank statement dated within the last seven days.'
        ], 'en')
        ->first();

    MessageModel::id($message_model['id'])->update([
            'label'         => 'Extraits bancaires obsolètes',
            'description'   => "Au moins un compte bancaire actif de la copropriété ne dispose d'aucun extrait daté des sept derniers jours."
        ], 'fr');
}

$message_model = MessageModel::search([
        ['name', '=', 'realestate.funding.fund_request.invalid_fiscal_year_status']
    ])
    ->read(['id'])
    ->first();

if(!$message_model) {
    $message_model = MessageModel::create([
            'name'          => 'realestate.funding.fund_request.invalid_fiscal_year_status',
            'type'          => 'accounting',
            'label'         => 'Fund request allocation unavailable',
            'description'   => 'The allocation of this fund request cannot be generated because the selected fiscal year must be pre-open, open or pre-closed.'
        ], 'en')
        ->first();

    MessageModel::id($message_model['id'])->update([
            'label'         => "Répartition de l'appel de fonds indisponible",
            'description'   => "La répartition de cet appel de fonds ne peut pas être générée car l'exercice comptable sélectionné doit être préouvert, ouvert ou préclôturé."
        ], 'fr');
}


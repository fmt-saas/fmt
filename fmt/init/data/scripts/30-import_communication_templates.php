<?php

use communication\template\Template;
use communication\template\TemplatePart;

['orm' => $orm] = eQual::inject(['orm']);

$events = $orm->disableEvents();


/*
    Templates codes and types

    Template code = même catégorisation que pour les Documents FS Nodes
        "general_meetings",
        "tender_documents",
        "maintenance_logs",
        "council_minutes",
        "legal_followup",
        "insurance_contracts",
        "syndic_contracts",
        "works_and_repairs",
        "sepa_mandates",
        "regulations",
        "operation_statements",
        "bank_statements",
        "supplier_contracts",
        "justifications",
        "internal_memos",
        "supplier_invoices",
        "ownership_transfers",

    TemplateTypes (unique)
        1: email
        2: sms
        3: notification
        4: form
        5: document
*/


/* General Assembly - Agenda */

// agenda
$template = Template::create([
        'code'          => 'general_meetings_agenda',
        'description'   => 'Ordre du jour d\'une assemblée de la copropriété.',
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => "Ordre du jour de l'{type} du {date}",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "type", "date"]'
]);
TemplatePart::create([
    'name'          => 'introduction',
    'value'         => "",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "date", "location", "type", "time_start"]'
]);
TemplatePart::create([
    'name'          => 'conclusion',
    'value'         => "<p>Pour que l'assemblée générale se déroule efficacement et ne dure pas plus longtemps que nécessaire, les copropriétaires sont invités à transmettre leurs questions au syndic par écrit dès qu'ils en ont connaissance, sans attendre la réunion.</p>
    <p>Cela concerne notamment les points inscrits à l'ordre du jour, y compris les décomptes et la comptabilité.</p>
    <p>Cette anticipation permettra d'apporter des réponses avant l'assemblée et d'éviter les prolongations inutiles.</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);
TemplatePart::create([
    'name'          => 'legal_notes',
    'value'         => "IMPORTANT :<br />
    <p>
    1) Modalité de consultation des documents relatifs aux points inscrits à l'ordre du jour :<br />
    Les documents sont disponibles sur simple demande au bureau du Syndic.
    </p>
    <p>
    2) Au cas où votre emploi du temps ne vous permettrait pas d'assister à l'assemblée générale, nous vous demandons de donner procuration à un autre copropriétaire ou une personne de votre choix pour vous représenter ; ceci afin de permettre à l'assemblée générale de se tenir valablement.<br />
    Dans le cas où le quorum n'est pas atteint, il est alors nécessaire de convoquer une deuxième assemblée générale ce qui représente des frais pour la copropriété et dérange une nouvelle fois les propriétaires.
    </p>
    <p>
    3) En cas de division du droit de propriété portant sur un lot privatif ou lorsque la propriété d'un lot privatif est grevée d'un droit d'emphytéose, de superficie, d'usufruit, d'usage ou d'habitation, le droit de participation aux délibérations de l'Assemblée Générale est suspendu jusqu'à ce que les intéressés désignent la personne qui sera leur mandataire.
    </p>
    <p>
    4) Toute demande ou remarque individuelle à propos de la comptabilité doit être faite 7 jours à l'avance.
    </p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

/* General Assembly - Invitation */

// email
$template = Template::create([
        'code'          => 'general_meetings_invitation_correspondence',
        'description'   => 'Convocation à une assemblée de la copropriété.',
        'category_id'   => 5,
        'type_id'       => 1
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => '<p>{condo} - Convocation à {assembly}</p>',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "date"]'
]);
TemplatePart::create([
    'name'          => 'body',
    'value'         => "<p>Bonjour {firstname} {lastname},</p><p><br></p><p>Vous êtes cordialement convié à une nouvelle assemblée des copropriétaires de la copropriété {condo}.</p><p><br></p><p>Veuillez trouver l'invitation et les détails en pièce jointe.</p><p><br></p><p>Bien cordialement,</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "firstname", "lastname", "date"]'
]);


// invitation (correspondence)
$template = Template::create([
        'code'          => 'general_meetings_invitation_correspondence',
        'description'   => 'Convocation à une assemblée de la copropriété.',
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => "Convocation à l'{type} du {date}",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "type", "date"]'
]);
TemplatePart::create([
    'name'          => 'introduction',
    'value'         => "
<p style=\"text-align: justify;\">Madame, Monsieur,</p><p><br></p><p style=\"text-align: justify;\">Vous êtes cordialement convié à l'{type} de l'association des copropriétaires dénommée&nbsp;{condo} qui se tiendra&nbsp;: &nbsp;</p><p><br></p><ul><li style=\"text-align: justify;\">Date : {date}</li><li style=\"text-align: justify;\">Lieu : {location}</li><li style=\"text-align: justify;\">Début de séance : {time_start}</li></ul><p><br></p><p style=\"text-align: justify;\">Afin de ne pas retarder l'ouverture de la séance, nous vous invitons à vous présenter au bureau de l'assemblée avec 15 minutes d'avance, muni de la présente convocation, pour y signer la liste de présences.</p><p><br></p><p style=\"text-align: justify;\">Suivant les dispositions de la loi du 4 février 2020 sur la copropriété, l'assemblée générale ne délibère valablement que si plus de la moitié des copropriétaires sont présents ou représentés, et pour autant qu'ils possèdent au moins la moitié des quotes-parts dans les parties communes. Si ce quorum n'est pas atteint, la loi nous contraint à convoquer une deuxième assemblée générale, ce qui entraîne à la fois des frais importants et une perte de temps regrettable.</p><p><br></p><p style=\"text-align: justify;\">Au cas où vous ne pourriez assister personnellement à la réunion, nous vous remercions de compléter le formulaire de procuration transmis en annexe de la présente et nous le renvoyer par email, par la poste ou le transmettre à votre mandataire.</p><p><br></p><p style=\"text-align: justify;\">Nous vous prions d'agréer, Madame, Monsieur, l'expression de nos sentiments distingués.</p><p style=\"text-align: justify;\"><br></p><p style=\"text-align: justify;\">Le syndic.</p>
    ",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "date", "location", "type", "time_start"]'
]);


// email (call_second_session - correspondence)
$template = Template::create([
        'code'          => 'general_meetings_invitation_second_session_correspondence',
        'description'   => 'Convocation à une assemblée de la copropriété.',
        'category_id'   => 5,
        'type_id'       => 1
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => '<p>{condo} - Convocation à {assembly}</p>',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "date"]'
]);
TemplatePart::create([
    'name'          => 'body',
    'value'         => "<p>Bonjour {firstname} {lastname},</p><p><br></p><p>Vous êtes cordialement convié à une nouvelle assemblée des copropriétaires de la copropriété {condo}.</p><p><br></p><p>Veuillez trouver l'invitation et les détails en pièce jointe.</p><p><br></p><p>Bien cordialement,</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "firstname", "lastname", "date"]'
]);


// invitation (call_second_session - correspondence)
$template = Template::create([
        'code'          => 'general_meetings_invitation_second_session_correspondence',
        'description'   => 'Convocation à une assemblée de la copropriété.',
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => "Convocation à l'{type} du {date}",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "type", "date"]'
]);
TemplatePart::create([
    'name'          => 'introduction',
    'value'         => "
<p style=\"text-align: justify;\">Madame, Monsieur,</p>
<p><br></p>
<p style=\"text-align: justify;\">
Vous êtes cordialement convié à l'{type} <strong>de seconde séance</strong> de l'association des copropriétaires dénommée&nbsp;{condo}, qui se tiendra&nbsp;:
</p>
<p><br></p>
<ul>
  <li style=\"text-align: justify;\">Date : {date}</li>
  <li style=\"text-align: justify;\">Lieu : {location}</li>
  <li style=\"text-align: justify;\">Début de séance : {time_start}</li>
</ul>
<p><br></p>
<p style=\"text-align: justify;\">
La présente assemblée générale est convoquée en <strong>seconde séance</strong>, la première assemblée générale n'ayant pu valablement délibérer faute d'avoir atteint le quorum légal.
</p>
<p><br></p>
<p style=\"text-align: justify;\">
<strong>En conséquence, aucun quorum de présence ou de représentation n'est requis pour cette assemblée générale de seconde séance.</strong>
L'assemblée pourra donc délibérer et prendre des décisions valablement, quel que soit le nombre de copropriétaires présents ou représentés, sous réserve du respect des majorités légales applicables à chaque point de l'ordre du jour.
</p>
<p><br></p>
<p style=\"text-align: justify;\">
Afin de ne pas retarder l'ouverture de la séance, nous vous invitons à vous présenter au bureau de l'assemblée avec 15 minutes d'avance, muni de la présente convocation, pour y signer la liste de présences.
</p>
<p><br></p>
<p style=\"text-align: justify;\">
Au cas où vous ne pourriez assister personnellement à la réunion, nous vous remercions de compléter le formulaire de procuration transmis en annexe de la présente et de nous le renvoyer par email, par la poste ou de le remettre à votre mandataire.
</p>
<p><br></p>
<p style=\"text-align: justify;\">
Nous vous prions d'agréer, Madame, Monsieur, l'expression de nos sentiments distingués.
</p>
<p><br></p>
<p style=\"text-align: justify;\">Le syndic.</p>
    ",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "date", "location", "type", "time_start"]'
]);


// General Meetings mandate
$template = Template::create([
        'code'          => 'general_meetings_mandate',
        'description'   => 'Mandat de procuration pour une assemblée de la copropriété.',
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => "Procuration",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "type", "date"]'
]);
// #todo - create parts according to existing template AssemblyMandate.print.html
TemplatePart::create([
    'name'          => 'introduction',
    'value'         => "
    ",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "date", "location", "type", "time_start"]'
]);


// General Meetings register
$template = Template::create([
        'code'          => 'general_meetings_register',
        'description'   => 'Liste des présences.',
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => "Liste des présences",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "type", "date"]'
]);
TemplatePart::create([
    'name'          => 'introduction',
    'value'         => "Liste des présences de l'{type} tenue à l'adresse {location} à la date du {date}.",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "date", "location", "type", "time_start"]'
]);
TemplatePart::create([
    'name'          => 'certification_full',
    'value'         => "<p>Certifiée sincère et véritable, la feuille de présence est arrêtée à ........ copropriétaires présents ou représentés sur {count_owners}, totalisant ensemble .......... quotités sur {count_shares}.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["count_owners", "count_shares"]'
]);
TemplatePart::create([
    'name'          => 'certification_signed',
    'value'         => "<p>Certifiée sincère et véritable, la feuille de présence est arrêtée à {count_representations} copropriétaires présents ou représentés sur {count_owners}, totalisant ensemble {count_represented_shares} quotités sur {count_shares}.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["count_representations", "count_owners", "count_represented_shares", "count_shares"]'
]);


/* General Assembly - Minutes */

// email
$template = Template::create([
        'code'          => 'general_meetings_minutes_correspondence',
        'description'   => 'Courrier de Procès verbal d\'Assemblée Générale.',
        'category_id'   => 5,
        'type_id'       => 1
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => '<p>{condo} - PV {assembly}</p>',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "date"]'
]);
TemplatePart::create([
    'name'          => 'body',
    'value'         => "<p>Madame, Monsieur,</p><p><br></p><p>Veuillez trouver en pièce jointe le procès-verbal de l'Assemblée Générale des copropriétaires de la copropriété <strong>{condo}</strong>, tenue le <strong>{date}</strong>.</p><p><br></p><p>Ce document reprend l'ensemble des décisions et résolutions adoptées lors de cette assemblée.</p><p><br></p><p>Nous restons à votre disposition pour toute question ou précision complémentaire.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "type", "date"]'
]);

// correspondence
$template = Template::create([
        'code'          => 'general_meetings_minutes_correspondence',
        'description'   => 'Courrier de Procès verbal d\'Assemblée Générale',
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => 'PV de l\'{type} du {date}',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "date"]'
]);
TemplatePart::create([
    'name'          => 'introduction',
    'variables'     => '["condo", "firstname", "lastname", "date", "condo_city", "time_start", "count_owners", "count_represented_owners", "count_shares", "count_represented_shares"]',
    'value'         => "
<p>Madame, Monsieur,</p>
<p>
Nous avons le plaisir de vous transmettre, en annexe à la présente, le
<strong>procès-verbal de l'Assemblée Générale des copropriétaires</strong> de la copropriété <strong>{condo}</strong>, qui s'est tenue le <strong>{date}</strong>.
</p>
<p>
Ce procès-verbal reprend l'ensemble des résolutions soumises au vote,
ainsi que les décisions adoptées conformément aux règles légales et statutaires.
</p>
<p>
Nous vous invitons à en prendre attentivement connaissance.
Conformément à la législation en vigueur, ce document fait foi des décisions prises par l'Assemblée Générale.
</p>
<p>
Nous restons bien entendu à votre disposition pour toute information complémentaire.
</p>
<p>
Veuillez agréer, Madame, Monsieur, l'expression de nos salutations distinguées.
</p>
    ",
    'template_id'   => $template['id']
]);

// Official minutes (document)
$template = Template::create([
        'code'          => 'general_meetings_minutes',
        'description'   => 'Procès verbal d\'Assemblée Générale',
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => 'PV de l\'{type} du {date}',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "assembly", "date"]'
]);
TemplatePart::create([
    'name'          => 'introduction',
    'value'         => "
<p>La liste de présences dûment signée dénombre {count_represented_owners} Copropriétaires présents ou réprésentés sur {count_owners}, représentant {count_represented_shares} quotités sur {count_shares}.
<p>Le <strong>{date} à {time_start}</strong>, les copropriétaires de l'immeuble <strong>{condo}</strong> à {condo_city} se sont réunis en assemblée générale sur convocation régulière adressée par le syndic à tous les copropriétaires.</p>
<p>Il a été dressé une feuille de présence qui a été signée par tous les copropriétaires présents et par les mandataires de ceux qui se sont fait représenter. Le quorum étant atteint, les membres peuvent débattre de l'ordre du jour.</p>
    ",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "condo_city", "date", "time_start", "count_owners", "count_represented_owners", "count_shares", "count_represented_shares"]'
]);
TemplatePart::create([
    'name'          => 'conclusion',
    'value'         => "
<p>L'Ordre du Jour étant épuisé, la séance est levée à <strong>{time_end}</strong>.</p>
<p>Il est rappelé que, conformément à l'article 3.87 §10 du Code civil, le syndic rédige le procès-verbal des décisions prises par l'assemblée générale avec indication des majorités obtenues et du nom des copropriétaires qui ont voté contre ou qui se sont abstenus.</p>
<p>À la fin de la séance et après lecture, ce procès-verbal est signé par le président de l'assemblée générale, par le secrétaire désigné lors de l'ouverture de la séance et par tous les copropriétaires encore présents à ce moment ou leurs mandataires.</p>
<p>Les membres de l'association des copropriétaires peuvent prendre à l'unanimité et par écrit toutes les décisions relevant des compétences de l'assemblée générale, à l'exception de celles qui doivent être passées par acte authentique. Le syndic en dresse le procès-verbal conformément à l'article 3.87 §11.</p>
<p>Le syndic consigne les décisions visées aux paragraphes 10 et 11 dans le registre prévu à l'article 3.93, §4, dans les trente jours suivant l'assemblée générale, et transmet celles-ci, dans le même délai, à tout titulaire d'un droit réel sur un lot disposant, le cas échéant en vertu de l'article 3.87, §1er, alinéa 2, du droit de vote à l'assemblée générale, et aux autres syndics. Si l'un d'eux n'a pas reçu le procès-verbal dans le délai fixé, il en informe le syndic par écrit.</p>
<p>Tout copropriétaire peut demander au juge d'annuler ou de réformer une décision irrégulière, frauduleuse ou abusive de l'assemblée générale si elle lui cause un préjudice personnel.</p>
<p>Cette action doit être intentée dans un délai de quatre mois, à compter de la date à laquelle l'assemblée générale a eu lieu, conformément à l'article 3.92 §3 du Code civil.</p>
<p>{condo_city}, le <strong>{date}</strong></p>
    ",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "date", "time_end", "condo_city"]'
]);
TemplatePart::create([
    'name'          => 'late_arrival_notice',
    'value'         => '<p>Le(s) propriétaire(s) suivant(s) est(sont) arrivé(es) après l’ouverture de la séance : {late_arrival}</p>',
    'template_id'   => $template['id'],
    'variables'     => '["late_arrival"]'
]);
TemplatePart::create([
    'name'          => 'early_departure_notice',
    'value'         => '<p>Le(s) propriétaire(s) suivant(s) a(ont) quitté(es) l’assemblée avant la fin : {early_departure}</p>',
    'template_id'   => $template['id'],
    'variables'     => '["early_departure"]'
]);

TemplatePart::create([
    'name'          => 'introduction.adjourned',
    'value'         => "",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'introduction.second_session',
    'value'         => "",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'conclusion.adjourned',
    'value'         => "",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'conclusion.second_session',
    'value'         => "",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);



/* Expense Statement */

// email
$template = Template::create([
        'code'          => 'expense_statement_correspondence',
        'description'   => 'Décompte de charges.',
        'category_id'   => 5,
        'type_id'       => 1
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => '<p>{condo} - Décompte de charges {period}</p>',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "period", "period_from", "period_to"]'
]);
TemplatePart::create([
    'name'          => 'body',
    'value'         => "<p>Bonjour,</p><p><br></p><p>Veuillez trouver en pièce jointe le décompte de charges relatif à la copropriété <strong>{condo}</strong> pour la période <strong>{period}</strong>.</p><p><br></p><p>Ce document détaille les charges réparties conformément aux décisions de l'Assemblée Générale et au règlement de copropriété.</p><p><br></p><p>Nous restons à votre disposition pour toute question ou précision complémentaire.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "period", "period_from", "period_to"]'
]);


// correspondence
$template = Template::create([
        'code'          => 'expense_statement_correspondence',
        'description'   => 'Décompte de charges',
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => 'Décompte de charges',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "period", "period_from", "period_to"]'
]);
TemplatePart::create([
    'name'          => 'introduction_period_end',
    'value'         => "<p><small><big>Madame, Monsieur,</big></small></p><p><small><big>Nous vous prions de trouver ci-joint le détail de votre participation dans le décompte de charges de a copropriété dénommée {condo} pour la période du {period}, et en particulier les documents suivants :</big></small></p><ol><li><small><big>Votre décompte de charges ;</big></small></li><li><small><big>Le détail de votre situation de compte copropriétaire ;</big></small></li><li><small><big>Le bilan comptable de la copropriété à la date de clôture ;</big></small></li><li><small><big>La liste des dépenses faisant partie du décompte ;</big></small></li></ol><p><small><big>Le montant total à payer ainsi que les modalités de paiement se trouvent dans le tableau ci-dessous.</big></small></p><p><small><big>Le montant tient compte d'un éventuel ancien solde, qu'il soit en votre faveur ou en faveur de la copropriété.</big></small></p><p><small><big>Nous restons à votre disposition pour toute question.</big></small></p><p><small><big>Cordialement,</big></small></p><p><small><big>Le syndic</big></small></p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "firstname", "lastname", "period", "period_from", "period_to", "document_date"]'
]);
TemplatePart::create([
    'name'          => 'introduction_document_date',
    'value'         => "<p><small><big>Madame, Monsieur,</big></small></p><p><small><big>Nous vous prions de trouver ci-joint le détail de votre participation dans le décompte de charges de la copropriété dénommée {condo} pour la période du {period_from} au {period_to}, et en particulier les documents suivants :</big></small></p><ol><li><small><big>Votre décompte de charges ;</big></small></li><li><small><big>Le détail de votre situation de compte copropriétaire arrêtée au {document_date} ;</big></small></li><li><small><big>Le bilan comptable de la copropriété à la date de clôture ;</big></small></li><li><small><big>La liste des dépenses faisant partie du décompte ;</big></small></li></ol><p><small><big>Vous trouverez les modalités de paiement dans l'encadré ci-dessous. Nous attirons votre attention sur le fait que le montant repris dans cet encadré correspond au montant de votre situation de compte au {document_date}. Tout mouvement ultérieur n'est donc pas pris en compte.</big></small></p><p><small><big>Nous rappelons aux copropriétaires bailleurs que la quote-part occupant est communiquée à titre purement indicatif, selon l'usage, ne connaissant pas les éventuelles dispositions particulières reprises dans votre contrat de bail. Il n'appartient pas au syndic d'intervenir en cas de différend entre le bailleur et son locataire.</big></small></p><p><small><big>Nous restons à votre disposition pour toute question.</big></small></p><p><small><big>Cordialement,</big></small></p><p><small><big>Le syndic</big></small></p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "firstname", "lastname", "period", "period_from", "period_to", "document_date"]'
]);
TemplatePart::create([
    'name'          => 'communication_payment_amount',
    'value'         => '<p>Le montant de <b>{remaining_amount}</b> doit être réglé avant le <b>{due_date}</b></p>',
    'template_id'   => $template['id'],
    'variables'     => '["remaining_amount", "due_date"]'
]);
TemplatePart::create([
    'name'          => 'communication_reimbursement',
    'value'         => '<p>Votre compte présente un solde créditeur de <b>{remaining_amount}</b> en votre faveur. Ce montant sera automatiquement déduit de votre prochain décompte de charges, ou pourra vous être remboursé sur simple demande écrite adressée au syndic.</p>',
    'template_id'   => $template['id'],
    'variables'     => '["remaining_amount"]'
]);
TemplatePart::create([
    'name'          => 'communication_no_action_required',
    'value'         => '<p>La situation de votre compte fait apparaître un solde nul. Les provisions versées couvrent intégralement le montant du décompte. <b>Aucune action de votre part n\'est requise.</b></p>',
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);



/* Fund Request */

// email
$template = Template::create([
        'code'          => 'fund_request_execution_correspondence',
        'description'   => 'Appel de fonds.',
        'category_id'   => 5,
        'type_id'       => 1
    ])
    ->first();

TemplatePart::create([
    'name'          => 'subject',
    'value'         => '{condo} - Appel de {type}',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "due_date", "type"]'
]);

TemplatePart::create([
    'name'          => 'body',
    'value'         => "<p>Bonjour,</p><p><br></p><p>Veuillez trouver en pièce jointe l'appel de {type} concernant la copropriété <strong>{condo}</strong>.</p><p>Le montant est payable pour le <strong>{due_date}</strong>, selon les modalités précisées dans le document annexé.</p><p>Nous vous remercions de votre attention et restons à votre disposition pour toute information complémentaire.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "due_date", "type"]'
]);

// correspondence
$template = Template::create([
        'code'          => 'fund_request_execution_correspondence',
        'description'   => 'Appel de fonds',
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => 'Appel de {type}',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "label", "type", "date_from", "date_to"]'
]);
TemplatePart::create([
    'name'          => 'introduction_with_date_range',
    'value'         => "<p>avec période Bonjour,</p><p><br></p><p>Veuillez trouver en pièce jointe l'appel de fonds concernant la copropriété <strong>{condo}</strong> pour la période <strong>{period}</strong>.</p><p>Le montant est payable pour le <strong>{due_date}</strong>, selon les modalités précisées dans le document annexé.</p><p><br></p><p>Nous vous remercions de votre attention et restons à votre disposition pour toute information complémentaire.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "label", "type", "date_from", "date_to"]'
]);
TemplatePart::create([
    'name'          => 'introduction_without_date_range',
    'value'         => "<p>sans période Bonjour,</p><p><br></p><p>Veuillez trouver en pièce jointe l'appel de fonds concernant la copropriété <strong>{condo}</strong> pour la période <strong>{period}</strong>.</p><p>Le montant est payable pour le <strong>{due_date}</strong>, selon les modalités précisées dans le document annexé.</p><p><br></p><p>Nous vous remercions de votre attention et restons à votre disposition pour toute information complémentaire.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "label", "type", "date_from", "date_to"]'
]);
TemplatePart::create([
    'name'          => 'introduction_with_due_balance',
    'value'         => "<p>avec situation de compte Bonjour,</p><p><br></p><p>Veuillez trouver en pièce jointe l'appel de fonds concernant la copropriété <strong>{condo}</strong> pour la période <strong>{period}</strong>.</p><p>Le montant est payable pour le <strong>{due_date}</strong>, selon les modalités précisées dans le document annexé.</p><p><br></p><p>Nous vous remercions de votre attention et restons à votre disposition pour toute information complémentaire.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "label", "type", "date_from", "date_to"]'
]);
TemplatePart::create([
    'name'          => 'communication_payment_amount',
    'value'         => '<p>Le montant de <b>{remaining_amount}</b> doit être réglé avant le <b>{due_date}</b></p>',
    'template_id'   => $template['id'],
    'variables'     => '["remaining_amount", "due_date"]'
]);
TemplatePart::create([
    'name'          => 'communication_reimbursement',
    'value'         => '<p>Votre compte présente un solde créditeur de <b>{remaining_amount}</b> en votre faveur. Ce montant sera automatiquement déduit de votre prochain décompte de charges, ou pourra vous être remboursé sur simple demande écrite adressée au syndic.</p>',
    'template_id'   => $template['id'],
    'variables'     => '["remaining_amount"]'
]);
TemplatePart::create([
    'name'          => 'communication_no_action_required',
    'value'         => '<p>La situation de votre compte fait apparaître un solde nul. Les provisions versées couvrent intégralement le montant du décompte. <b>Aucune action de votre part n\'est requise.</b></p>',
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

// Fund Request Reminder
$template = Template::create([
        'code'          => 'payment_reminder_correspondence',
        'description'   => 'Rappel de paiement.',
        'category_id'   => 5,
        'type_id'       => 1
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject',
    'value'         => '<p>{condo} - Rappel de paiement</p>',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "emission_date", "due_amount"]'
]);
TemplatePart::create([
    'name'          => 'body',
    'value'         => "<p>Bonjour,</p><p><br></p><p>Sauf erreur ou omission de notre part, la situation de votre compte au sein de la copropriété <strong>{condo}</strong> présente encore un montant ouvert de <strong>{due_amount}</strong> à la date du <strong>{emission_date}</strong>.</p><p><br></p><p>Nous vous invitons à régulariser la situation dans les meilleurs délais ou à nous contacter si votre paiement a déjà été effectué.</p><p><br></p><p>Nous restons à votre disposition pour toute question.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "emission_date", "due_amount"]'
]);

// correspondence
$template = Template::create([
        'code'          => 'payment_reminder_correspondence',
        'description'   => 'Rappel de paiement',
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->first();
TemplatePart::create([
    'name'          => 'subject_reminder',
    'value'         => 'Rappel de paiement {level}',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "emission_date", "level"]'
]);

TemplatePart::create([
    'name'          => 'subject_final_notice',
    'value'         => 'Final notice - Situation de compte au {emission_date}',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "emission_date", "level"]'
]);

TemplatePart::create([
    'name'          => 'introduction_reminder_1',
    'value'         => "<p>Bonjour,</p><p><br></p><p>Veuillez trouver en pièce jointe un premier rappel de paiement relatif à votre situation de compte au sein de la copropriété <strong>{condo}</strong>.</p><p><br></p><p>Le solde ouvert repris au rappel s'élève à <strong>{due_amount}</strong> à la date du <strong>{emission_date}</strong>.</p><p><br></p><p>Nous vous invitons à régulariser cette situation pour le <strong>{due_date}</strong>, si le paiement n'a pas déjà été effectué entre-temps.</p><p><br></p><p>Nous vous remercions de votre attention et restons à votre disposition pour toute information complémentaire.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "emission_date", "due_amount", "due_date"]'
]);

TemplatePart::create([
    'name'          => 'introduction_reminder_2',
    'value'         => "<p>Bonjour,</p><p><br></p><p>Sauf erreur ou paiement récent de votre part, nous constatons que le solde ouvert relatif à votre situation de compte au sein de la copropriété <strong>{condo}</strong> reste impayé.</p><p><br></p><p>Le montant actuellement dû s'élève à <strong>{due_amount}</strong> à la date du <strong>{emission_date}</strong>.</p><p><br></p><p>Nous vous invitons à régulariser cette situation pour le <strong>{due_date}</strong>.</p><p><br></p><p>Nous vous remercions de votre attention et restons à votre disposition pour toute information complémentaire.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "emission_date", "due_amount", "due_date"]'
]);

TemplatePart::create([
    'name'          => 'introduction_reminder_3',
    'value'         => "<p>Bonjour,</p><p><br></p><p>Malgré nos précédents rappels, nous constatons que votre situation de compte au sein de la copropriété <strong>{condo}</strong> présente toujours un solde ouvert.</p><p><br></p><p>Le montant actuellement dû s'élève à <strong>{due_amount}</strong> à la date du <strong>{emission_date}</strong>.</p><p><br></p><p>Nous vous demandons de bien vouloir régulariser cette situation pour le <strong>{due_date}</strong>.</p><p><br></p><p>À défaut de paiement dans ce délai, des mesures complémentaires pourront être envisagées conformément aux règles applicables au recouvrement des charges de copropriété.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "emission_date", "due_amount", "due_date"]'
]);

TemplatePart::create([
    'name'          => 'introduction_reminder_4',
    'value'         => "<p>Bonjour,</p><p><br></p><p>Malgré plusieurs rappels restés sans régularisation, votre situation de compte au sein de la copropriété <strong>{condo}</strong> présente toujours un solde ouvert.</p><p><br></p><p>Le montant actuellement dû s'élève à <strong>{due_amount}</strong> à la date du <strong>{emission_date}</strong>.</p><p><br></p><p>Nous vous demandons de procéder au paiement complet pour le <strong>{due_date}</strong>.</p><p><br></p><p>À défaut de régularisation dans ce délai, le dossier pourra être transmis pour suite utile, avec les frais et intérêts éventuels qui pourraient en découler.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "emission_date", "due_amount", "due_date"]'
]);

TemplatePart::create([
    'name'          => 'introduction_final_notice',
    'value'         => "<p>Bonjour,</p><p><br></p><p>Malgré nos précédents rappels, votre situation de compte au sein de la copropriété <strong>{condo}</strong> n'a pas été régularisée.</p><p><br></p><p>Le montant actuellement dû s'élève à <strong>{due_amount}</strong> à la date du <strong>{emission_date}</strong>.</p><p><br></p><p>La présente constitue un dernier rappel avant transmission éventuelle du dossier pour recouvrement.</p><p><br></p><p>Nous vous demandons de procéder au paiement complet pour le <strong>{due_date}</strong>.</p><p><br></p><p>À défaut de paiement dans ce délai, le dossier pourra être transmis pour suite utile, sans autre rappel, avec les frais, intérêts et indemnités éventuels qui pourraient en découler.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "emission_date", "due_amount", "due_date"]'
]);

TemplatePart::create([
    'name'          => 'communication_payment_amount',
    'value'         => '<p>Le montant de <b>{due_amount}</b> doit être réglé avant le <b>{due_date}</b></p>',
    'template_id'   => $template['id'],
    'variables'     => '["due_amount", "due_date", "emission_date"]'
]);


/* Accounting Statements documents */


$template = Template::create([
        'code'          => 'mandate_form',
        'description'   => "Formulaire de procuration",
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->read(['id'])
    ->first();

TemplatePart::create([
    'name'          => 'subject',
    'value'         => "Procuration",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'owner_undersign',
    'value'         => implode('', [
        "<p>Je soussigné(e), <strong>{representative_owner}</strong>,</p>",
        "<p>Demeurant à l'adresse : <strong>{representative_owner_address}</strong>,</p>",
        "<p>Propriétaire du/des lot(s) suivant(s) au sein de la copropriété <strong>{condo}</strong></p>"
    ]),
    'template_id'   => $template['id'],
    'variables'     => '["representative_owner", "representative_owner_address", "condo"]'
]);

TemplatePart::create([
    'name'          => 'owner_representation',
    'value'         => "<p>Pour me représenter à l'Assemblée Générale des copropriétaires qui se tiendra le <strong>{assembly_date}</strong>, à <strong>{assembly_location}</strong>,<br />et pour voter en mon nom sur toutes les résolutions inscrites à l'ordre du jour, ainsi que sur toutes questions pouvant être soumises à l'assemblée.</p>",
    'template_id'   => $template['id'],
    'variables'     => '["assembly_date", "assembly_location"]'
]);

TemplatePart::create([
    'name'          => 'notice',
    'value'         => "<p>IMPORTANT: Rappel de l'article 3-87 §7 du code civil. <br />« Nul ne peut accepter plus de trois procurations. Toutefois, un mandataire peut recevoir plus de trois procurations de vote si le total des voix dont il dispose lui-même et de celles de ses mandants n'excède pas 10% du total des voix affectées à l'ensemble des lots de la copropriété. »</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

$template = Template::create([
        'code'          => 'general_ledger',
        'description'   => "Grand Livre",
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->read(['id'])
    ->first();

TemplatePart::create([
    'name'          => 'subject',
    'value'         => "<p>Grand Livre du {date_from} au {date_to}</p>",
    'template_id'   => $template['id'],
    'variables'     => '["date_from", "date_to", "condo"]'
]);

$template = Template::create([
        'code'          => 'general_balance',
        'description'   => "Balance Générale",
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->read(['id'])
    ->first();

TemplatePart::create([
    'name'          => 'subject',
    'value'         => "<p>Balance Générale au {date_to} {filter}</p>",
    'template_id'   => $template['id'],
    'variables'     => '["date_to", "filter"]'
]);

$template = Template::create([
        'code'          => 'balance_sheet',
        'description'   => "Bilan comptable",
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->read(['id'])
    ->first();

TemplatePart::create([
    'name'          => 'subject',
    'value'         => "<p>Bilan comptable au {date_to}</p>",
    'template_id'   => $template['id'],
    'variables'     => '["date_to", "condo"]'
]);

$template = Template::create([
        'code'          => 'expense_summary',
        'description'   => "Dépenses courantes",
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->read(['id'])
    ->first();

TemplatePart::create([
    'name'          => 'subject',
    'value'         => "<p>Dépenses courantes du {date_from} au {date_to}</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "date_from", "date_to"]'
]);

$template = Template::create([
        'code'          => 'owner_account_statement',
        'description'   => "Détail de votre compte propriétaire",
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->read(['id'])
    ->first();

TemplatePart::create([
    'name'          => 'subject',
    'value'         => "<p>Détail de votre compte propriétaire au {date_to}</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "date_from", "date_to"]'
]);

/* Funding reminder */

// email
$template = Template::create([
    'code'          => 'payment_reminder',
    'description'   => 'Rappel paiement d\'un financement.',
    'category_id'   => 5,
    'type_id'       => 1
])
    ->first();

TemplatePart::create([
    'name'          => 'subject',
    'value'         => '<p>Échéance de paiement dépassée</p>',
    'template_id'   => $template['id'],
    'variables'     => '["condo", "due_date", "due_amount"]'
]);

TemplatePart::create([
    'name'          => 'body',
    'value'         => "<p>Bonjour {firstname} {lastname},</p><p><br></p><p>Nous nous permettons de vous contacter car, sauf erreur de notre part, nous n'avons pas encore reçu le règlement d'un montant de {due_amount}, dont l'échéance était fixée au {due_date}.</p><p><br></p><p>Bien cordialement,</p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "firstname", "lastname", "address_recipient", "due_date", "due_amount"]'
]);



/** OwnershipTransfer */

$template = Template::create([
        'code'          => 'ownership_transfer_correspondence',
        'description'   => "Dossier de mutation - email d'accompagnement",
        'category_id'   => 5,
        'type_id'       => 1
    ])
    ->read(['id'])
    ->first();

TemplatePart::create([
    'name'          => 'subject',
    'value'         => "Demande d’informations / Convention de cession du droit de propriété",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'body',
    'value'         => "<p>Bonjour,</p><p>Dans le cadre de la perspective de vente d’un ou plusieurs lots situés au sein de la copropriété {condo}, vous trouverez en pièce jointe les informations disponibles à ce jour concernant la situation de la copropriété et des lots concernés.</p><p>Nous restons bien entendu à disposition pour toute précision complémentaire que vous jugeriez utile dans le cadre de la suite de la procédure.</p><p>Bien cordialement,<br /><strong>L’équipe de gestion</strong><br /><em>{managing_agent}</em><br /></p>",
    'template_id'   => $template['id'],
    'variables'     => '["condo", "managing_agent"]'
]);

$template = Template::create([
        'code'          => 'ownership_transfer_settlement_seller_correspondence',
        'description'   => "Régularisation comptable d'une mutation - email au cédant",
        'category_id'   => 5,
        'type_id'       => 1
    ])
    ->read(['id'])
    ->first();

TemplatePart::create([
    'name'          => 'subject',
    'value'         => 'Régularisation comptable de votre mutation',
    'template_id'   => $template['id'],
    'variables'     => '["firstname", "lastname", "condo", "settlement", "date"]'
]);

TemplatePart::create([
    'name'          => 'body',
    'value'         => '<p>Veuillez trouver en annexe la régularisation comptable établie à la suite de votre mutation.</p>',
    'template_id'   => $template['id'],
    'variables'     => '["firstname", "lastname", "condo", "settlement", "date"]'
]);

$template = Template::create([
        'code'          => 'ownership_transfer_settlement_buyer_correspondence',
        'description'   => "Régularisation comptable d'une acquisition - email à l'acquéreur",
        'category_id'   => 5,
        'type_id'       => 1
    ])
    ->read(['id'])
    ->first();

TemplatePart::create([
    'name'          => 'subject',
    'value'         => 'Régularisation comptable de votre acquisition',
    'template_id'   => $template['id'],
    'variables'     => '["firstname", "lastname", "condo", "settlement", "date"]'
]);

TemplatePart::create([
    'name'          => 'body',
    'value'         => '<p>Veuillez trouver en annexe la régularisation comptable établie à la suite de votre acquisition.</p>',
    'template_id'   => $template['id'],
    'variables'     => '["firstname", "lastname", "condo", "settlement", "date"]'
]);

$template = Template::create([
        'code'          => 'ownership_transfer_paragraph_1',
        'description'   => "Dossier de mutation - paragraphe 1",
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->read(['id'])
    ->first();

TemplatePart::create([
    'name'          => 'seller_arrears_some_description',
    'value'         => "<p>OUI, il existe des arriérés qui s’élèvent à ce jour au montant de <strong>{amount} €</strong>.</p><p><br></p><p><em>Ce montant ne comprend pas les majorations, pénalités financières, intérêts, frais et dépens résultant des statuts de la copropriété, de décisions d’assemblées générales ou de décisions judiciaires. Le décompte définitif ne pourra être arrêté qu’au jour de la réception des sommes dues.</em></p><p>&nbsp;</p><p><em>Nous rappelons également que le copropriétaire cédant restera redevable de sa quote-part dans le(s) décompte(s) de charges à établir jusqu’à la date de signature de l’acte authentique, ainsi que des honoraires du syndic liés à la gestion du dossier de transfert de propriété.</em></p>",
    'template_id'   => $template['id'],
    'variables'     => '["amount"]'
]);

TemplatePart::create([
    'name'          => 'seller_arrears_none_description',
    'value'         => "<p>NON, il n’existe aucun arriéré à ce jour.</p><p><br></p><p><em>Nous rappelons toutefois que le copropriétaire cédant restera redevable de sa quote-part dans le(s) décompte(s) de charges à établir jusqu’à la date de signature de l’acte authentique, ainsi que des honoraires du syndic liés à la gestion du dossier de transfert de propriété.</em></p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'refer_to_paragraph_2',
    'value'         => "<p>Veuillez vous référez au point correspondant dans le pagraphe 2.</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'fund_balances_description',
    'value'         => "<p>Veuillez trouver la situation des différents fonds dans le récapitulatif suivant.</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'scheduled_fund_requests_description',
    'value'         => "<p>Voir les points fonds de réserve, fonds de roulement et budget du dernier PV de l’AG.</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);


TemplatePart::create([
    'name'          => 'judiciary_procedures_description',
    'value'         => "<p>Voir le point « procédures judiciaires encours » du dernier PV de l’AG.</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);


TemplatePart::create([
    'name'          => 'general_assembly_minutes_description',
    'value'         => "<p>Voir annexes ci-jointes..</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);


TemplatePart::create([
    'name'          => 'latest_balance_sheet_description',
    'value'         => "<p>Voir annexes ci-jointes..</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);


$template = Template::create([
        'code'          => 'ownership_transfer_paragraph_2',
        'description'   => "Dossier de mutation - paragraphe 2",
        'category_id'   => 5,
        'type_id'       => 5
    ])
    ->read(['id'])
    ->first();

TemplatePart::create([
    'name'          => 'seller_arrears_some_description',
    'value'         => "<p>OUI, il existe des arriérés.</p><p><br></p><p><em>Ce montant ne comprend pas les majorations, pénalités financières, intérêts, frais et dépens résultant des statuts de la copropriété, de décisions d’assemblées générales ou de décisions judiciaires. Le décompte définitif ne pourra être arrêté qu’au jour de la réception des sommes dues.</em></p><p><br></p><p><em>*Les provisions complémentaires sont réclamées au nom et pour compte de la copropriété en vue de s’assurer de ne pas devoir réclamer un éventuel décompte de régularisation trop important au profit de la copropriété, celui-ci est calculé sur une moyenne de 3 mois de charges.</em></p><p><br></p><p><em>**Ces frais seront facturés dans le prochain décompte de charges du par le cédant.</em></p><p><br></p><p><em>Nous rappelons également que le copropriétaire cédant restera redevable de sa quote-part dans le(s) décompte(s) de charges à établir jusqu’à la date de signature de l’acte authentique.</em></p>",
    'template_id'   => $template['id'],
    'variables'     => '["amount"]'
]);

TemplatePart::create([
    'name'          => 'seller_arrears_none_description',
    'value'         => "<p>NON, il n’existe aucun arriéré à ce jour, cependant, merci de vous référer au tableau ci-dessous.</p><p><br></p><p><em>*Les provisions complémentaires sont réclamées au nom et pour compte de la copropriété en vue de s’assurer de ne pas devoir réclamer un éventuel décompte de régularisation trop important au profit de la copropriété, celui-ci est calculé sur une moyenne de 3 mois de charges.</em></p><p><br></p><p><em>**Ces frais seront facturés dans le prochain décompte de charges du par le cédant.</em></p><p><br></p><p><em>﻿﻿Nous rappelons également que le copropriétaire cédant restera redevable de sa quote-part dans le(s) décompte(s) de charges à établir jusqu’à la date de signature de l’acte authentique.</em></p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'maintenance_expenses_description',
    'value'         => "<p>Voir annexes ci-jointes, dernier PV de l’AG.</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'fund_requests_description',
    'value'         => "<p>Voici un tableau récapitulatif des appels relatifs à l'exercice en cours (montants appelés et planifiés).</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'commons_acquisitions_description',
    'value'         => "<p>Veuillez-vous référer aux derniers procès-verbaux d’AG.</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'condominium_debts_description',
    'value'         => "<p>Veuillez-vous référer aux derniers procès-verbaux d’assemblée générale.</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

TemplatePart::create([
    'name'          => 'bank_loan_description',
    'value'         => "<p>Voici un tableau avec les emprunts contractés à ce jour et le ou les soldes restant dûs par lot concerné par la cession.</p>",
    'template_id'   => $template['id'],
    'variables'     => '[]'
]);

$orm->enableEvents($events);

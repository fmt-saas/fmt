<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use communication\email\Email;
use communication\template\Template;
use fmt\core\Mail;
use identity\Organisation;
use equal\email\Email as EmailMessage;
use equal\email\EmailAttachment;
use realestate\governance\AssemblyMinutesCorrespondence;
use realestate\management\ManagementProcess;

[$params, $providers] = eQual::announce([
    'description'   => "Send a single email for a given Assembly Invitation.",
    'params'        => [
        'id' =>  [
            'type'             => 'many2one',
            'foreign_object'   => 'realestate\governance\AssemblyMinutesCorrespondence',
            'description'      => 'Identifier of the Assembly item (resolution).',
        ]
    ],
    'response'      => [
        'content-type'  => 'application/json',
        'charset'       => 'utf-8',
        'accept-origin' => '*'
    ],
    'providers'     => ['context',]
]);

/**
 * @var \equal\php\Context                  $context
 */
['context' => $context] = $providers;

if(!isset($params['id'])) {
    throw new Exception("missing_id", EQ_ERROR_INVALID_PARAM);
}

/*
    Sending an email is one possible type of invitation.
    The email is treated as a channel that serves as an envelope to send the personalized General Assembly invitation document.
*/

// generate signature
$organisation = Organisation::id(1)->read(['signature'])->first();

$signature = '';

if($organisation) {
    $signature = $organisation['signature'] ?? '';
}

$assemblyMinutesCorrespondence = AssemblyMinutesCorrespondence::id($params['id'])
    ->read([
        'condo_id' => ['id', 'name'],
        'name',
        'is_sent',
        'communication_method',
        'recipient_identity_id' => ['firstname', 'lastname', 'lang_id', 'email', 'email_alt'],
        'ownership_id' => ['id', 'name'],
        'assembly_id' => ['name', 'assembly_date', 'assembly_type'],
        'document_id'
    ])
    ->first();

if(!$assemblyMinutesCorrespondence) {
    throw new Exception("unknown_assembly_invitation", EQ_ERROR_INVALID_PARAM);
}

if($assemblyMinutesCorrespondence['communication_method'] !== 'email') {
    throw new Exception("invalid_communication_method", EQ_ERROR_INVALID_PARAM);
}

if($assemblyMinutesCorrespondence['is_sent']) {
    throw new Exception("correspondence_already_sent", EQ_ERROR_INVALID_PARAM);
}

// #memo - document is expected to have been generated beforehand
if(!$assemblyMinutesCorrespondence['document_id']) {
    throw new Exception("missing_invite_document", EQ_ERROR_INVALID_PARAM);
}

// retrieve template (subject & body)
$subject = '';
$body = '';

$template = Template::search([
        ['code', '=', 'general_meetings_minutes_correspondence'],
        ['type', '=', 'email']
    ])
    ->read( ['id','parts_ids' => ['name', 'value']])
    ->first(true);

foreach($template['parts_ids'] as $part_id => $part) {
    if($part['name'] == 'subject') {
        $subject = strip_tags($part['value']);

        $map_values = [
            'assembly'  => $assemblyMinutesCorrespondence['assembly_id']['name'],
            'condo'     => $assemblyMinutesCorrespondence['condo_id']['name'],
            'date'      => $assemblyMinutesCorrespondence['assembly_id']['assembly_date']
        ];

        // Replace {var} items with corresponding values, set in $map_values
        $subject = preg_replace_callback('/\{(\w+)\}/', function ($matches) use ($map_values) {
            $key = $matches[1];
            return $map_values[$key] ?? '';
        }, $subject);
    }
    elseif($part['name'] == 'body') {
        $body = $part['value'];

        $map_values = [
            'firstname' => $assemblyMinutesCorrespondence['recipient_identity_id']['firstname'] ?? '',
            'lastname'  => $assemblyMinutesCorrespondence['recipient_identity_id']['lastname'] ?? '',
            'condo'     => $assemblyMinutesCorrespondence['condo_id']['name'],
            'date'      => $assemblyMinutesCorrespondence['assembly_id']['assembly_date'],
        ];

        // Replace {var} items with corresponding values, set in $map_values
        $body = preg_replace_callback('/\{(\w+)\}/', function ($matches) use ($map_values) {
            $key = $matches[1];
            return $map_values[$key] ?? '';
        }, $body);

        if(strlen($signature)) {
            $body .= "<br><br>" . $signature;
        }
    }
}

$recipientIdentity = $assemblyMinutesCorrespondence['recipient_identity_id'];
$primary_email = $recipientIdentity['email'] ?? null;
$secondary_email = $recipientIdentity['email_alt'] ?? null;

if(is_null($primary_email)) {
    $primary_email = $secondary_email;
    $secondary_email = null;
}

if(is_null($primary_email)) {
    throw new \Exception('missing_mandatory_email', EQ_ERROR_INVALID_CONFIG);
}

// create message
$message = new EmailMessage();
$message->setTo($primary_email)
        ->setSubject($subject)
        ->setContentType("text/html")
        ->setBody($body);

if(!is_null($secondary_email) && strcasecmp($secondary_email, $primary_email) !== 0) {
    $message->addCc($secondary_email);
}

$managementProcess = ManagementProcess::search(['code', '=', 'governance'])->read(['mailbox_id'])->first();
if(!$managementProcess || !$managementProcess['mailbox_id']) {
    throw new Exception('missing_mandatory_mailbox', EQ_ERROR_INVALID_CONFIG);
}

// queue message
$email_id = Mail::queue(
    $message,
    'realestate\governance\AssemblyMinutesCorrespondence',
    $assemblyMinutesCorrespondence['id']
);

if(!$email_id) {
    throw new Exception('email_not_queued', EQ_ERROR_INVALID_CONFIG);
}

Email::id($email_id)->update([
        'condo_id'                  => $assemblyMinutesCorrespondence['condo_id']['id'],
        'mailbox_id'                => $managementProcess['mailbox_id'],
        'attachment_documents_ids'  => [ $assemblyMinutesCorrespondence['document_id'] ]
    ]);

// mark invitation as sent
AssemblyMinutesCorrespondence::id($assemblyMinutesCorrespondence['id'])
    ->update([
        'sent_date' => time(),
        'is_sent'   => true
    ]);

$context->httpResponse()
        ->status(201)
        ->send();

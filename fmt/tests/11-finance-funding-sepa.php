<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use finance\accounting\Account;
use finance\bank\CondominiumBankAccount;
use realestate\property\Condominium;
use realestate\sale\pay\Funding;

/*
TEST SET POSTULATE (SEPA / XML / FUNDING)

This test set assumes that the autonomous test environment is initialized
with the accounting and real-estate context from `init/test`, including:

- the validated test condominium identified by registration number 0554791203,
- an active chart of accounts imported and activated for this condominium,
- at least two active CondominiumBankAccounts attached to this condominium:
    - one current bank account (bank_account_type = 'bank_current'),
    - one savings bank account (bank_account_type = 'bank_savings'),
- an accounting account with operation_assignment = 'bank_transfer'.

The purpose of this test set is NOT to validate the full accounting workflows
(journals, postings, reconciliations), but to verify the SEPA pipeline end-to-end:

1) XML structural validation against ISO 20022 pain.001.001.03 XSD,
2) SEPA XML generation from a minimal, coherent Funding object,
3) XSD validation of the generated SEPA XML.

These tests are intentionally pragmatic and environment-dependent, and are
meant to catch regressions in SEPA generation and schema compliance.
*/

$providers = eQual::inject(['context', 'orm', 'auth', 'access']);

$tests = [

        '1101' => [
            'description'       => "Test a valid SEPA XML.",
            'return'            => ['boolean'],
            'arrange'           => function() {
                    $xml = <<<XML
                    <?xml version="1.0" encoding="UTF-8"?>
                    <Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.001.001.03"
                            xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
                    <CstmrCdtTrfInitn>
                    <GrpHdr>
                    <MsgId>BATCH-1766054754-MSG</MsgId>
                    <CreDtTm>2025-12-18T10:45:54</CreDtTm>
                    <NbOfTxs>1</NbOfTxs>
                    <CtrlSum>113.38</CtrlSum>
                    <InitgPty>
                        <Nm>ACP COURTE-PAILLE</Nm>
                    </InitgPty>
                    </GrpHdr>
                    <PmtInf>
                    <PmtInfId>BATCH-1766054754</PmtInfId>
                    <PmtMtd>TRF</PmtMtd>
                    <BtchBookg>false</BtchBookg>
                    <NbOfTxs>1</NbOfTxs>
                    <CtrlSum>113.38</CtrlSum>
                    <PmtTpInf>
                        <InstrPrty>NORM</InstrPrty>
                        <SvcLvl>
                        <Cd>SEPA</Cd>
                        </SvcLvl>
                    </PmtTpInf>
                    <ReqdExctnDt>2025-12-18</ReqdExctnDt>
                    <Dbtr>
                        <Nm>ACP COURTE-PAILLE</Nm>
                    </Dbtr>
                    <DbtrAcct>
                        <Id>
                        <IBAN>BE03068955349084</IBAN>
                        </Id>
                    </DbtrAcct>
                    <DbtrAgt>
                        <FinInstnId>
                        <BIC>GKCCBEBB</BIC>
                        </FinInstnId>
                    </DbtrAgt>
                    <ChrgBr>SLEV</ChrgBr>
                    <CdtTrfTxInf>
                        <PmtId>
                        <EndToEndId>522001873513</EndToEndId>
                        </PmtId>
                        <Amt>
                        <InstdAmt Ccy="EUR">113.38</InstdAmt>
                        </Amt>
                        <CdtrAgt>
                        <FinInstnId>
                        <BIC>GEBABEBB</BIC>
                        </FinInstnId>
                        </CdtrAgt>
                        <Cdtr>
                        <Nm>VINCOTTE</Nm>
                        </Cdtr>
                        <CdtrAcct>
                        <Id>
                        <IBAN>BE25210041441482</IBAN>
                        </Id>
                        </CdtrAcct>
                        <RmtInf>
                        <Ustrd>522001873513</Ustrd>
                        </RmtInf>
                    </CdtTrfTxInf>
                    </PmtInf>
                    </CstmrCdtTrfInitn>
                    </Document>
                    XML;

                    return $xml;
                },
            'act'               => function($xml) {
                    return $xml;
                },
            'assert'            => function($xml) {
                    $result = eQual::run('get', 'xml-validate', [
                            'xml'       => $xml,
                            'schema_id' => 'pain.001.001.03',
                            'package'   => 'finance'
                        ]);

                    return $result['result'];
                },
            'rollback'          => function() {
                }
        ],


        '1102' => [
            'description'       => "Test a non-valid SEPA XML.",
            'return'            => ['boolean'],
            'arrange'           => function() {
                    $xml = <<<XML
                    <?xml version="1.0" encoding="UTF-8"?>
                    <Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.001.001.03"
                            xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
                    <CstmrCdtTrfInitn>
                    </Document>
                    XML;

                    return $xml;
                },
            'act'               => function($xml) {
                    return $xml;
                },
            'assert'            => function($xml) {
                    $result = eQual::run('get', 'xml-validate', [
                            'xml'       => $xml,
                            'schema_id' => 'pain.001.001.03',
                            'package'   => 'finance'
                        ]);

                    return !((bool) $result['result']);
                },
            'rollback'          => function() {
                }
        ],

    '1103' => [
            'description'       => "Test SEPA validity from a Funding.",
            'help'              => "This test assumes that the autonomous test environment is initialized with:
                - the validated condominium identified by registration number 0554791203,
                - two active CondominiumBankAccounts for this condominium:
                    - one current bank account (bank_current),
                    - one savings bank account (bank_savings),
                - a valid chart of accounts with an accounting account assigned to operation_assignment = 'bank_transfer'.
            ",
            'return'            => ['boolean'],
            'arrange'           => function() {
                    $condominium = Condominium::search(['registration_number', '=', '0554791203'])
                        ->read(['id'])
                        ->first();

                    if(!$condominium) {
                        throw new Exception('missing_test_condominium');
                    }

                    $originBankAccount = CondominiumBankAccount::search([
                            ['condo_id', '=', $condominium['id']],
                            ['bank_account_type', '=', 'bank_current']
                        ])
                        ->first();
                    $targetBankAccount = CondominiumBankAccount::search([
                            ['condo_id', '=', $condominium['id']],
                            ['bank_account_type', '=', 'bank_savings']
                        ])
                        ->first();

                    $accountingAccount = Account::search([
                            ['condo_id', '=', $condominium['id']],
                            ['operation_assignment', '=', 'bank_transfer']
                        ])
                        ->first();

                    if(!$originBankAccount || !$targetBankAccount || !$accountingAccount) {
                        throw new Exception('incomplete_test_accounting_context');
                    }

                    $funding = Funding::create([
                            'condo_id'                      => $condominium['id'],
                            'description'                   => 'Test Funding',
                            'funding_type'                  => 'misc_operation',
                            'due_amount'                    => -100.00,
                            'is_paid'                       => false,
                            'bank_account_id'               => $originBankAccount['id'],
                            'counterpart_bank_account_id'   => $targetBankAccount['id'],
                            'payment_reference'             => '522001873513',
                            'accounting_account_id'         => $accountingAccount['id'],
                            'due_date'                      => time()
                        ])
                        ->first();

                    return $funding;
                },
            'act'               => function($funding) {
                    $xml = eQual::run('get', 'sale_pay_Funding_sepa', ['id' => $funding['id']]);
                    return $xml;
                },
            'assert'            => function($xml) {
                    $result = eQual::run('get', 'xml-validate', [
                            'xml'       => $xml,
                            'schema_id' => 'pain.001.001.03',
                            'package'   => 'finance'
                        ]);

                    return $result['result']
                        && strpos($xml, '<BtchBookg>false</BtchBookg>') !== false;
                },
            'rollback'          => function() {
                    Funding::search(['description', '=', 'Test Funding'])->delete(true);
                }
        ]

];

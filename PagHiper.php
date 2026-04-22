<?php
/**
 * PagHiper PIX + Boleto para FOSSBilling
 * Versão final estável – FOSSBilling 24.x
 * PIX + boleto + webhook + baixa automática
 */

class Payment_Adapter_PagHiper extends Payment_AdapterAbstract implements FOSSBilling\InjectionAwareInterface
{
    protected ?Pimple\Container $di = null;

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public function __construct(private $config)
    {
        if (
            empty($this->config['api_key']) ||
            empty($this->config['token'])
        ) {
            throw new Payment_Exception(
                'API Key ou Token da PagHiper não configurados'
            );
        }
    }

    public static function getConfig()
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => 'PagHiper PIX + Boleto com webhook automático',
            'logo' => [
                'logo' => 'paghiper.png',
                'height' => '35px',
                'width' => '110px',
            ],
            'form' => [
                'api_key' => [
                    'text',
                    [
                        'label' => 'API Key',
                        'description' => 'API Key da sua conta PagHiper',
                        'required' => true,
                    ],
                ],
                'token' => [
                    'text',
                    [
                        'label' => 'Token',
                        'description' => 'Token da sua conta PagHiper',
                        'required' => true,
                    ],
                ],
            ],
        ];
    }

    /**
     * Render botão de pagamento
     */
    public function getHtml($api_admin, $invoice_id, $subscription)
    {
        try {
            $invoice = $api_admin->invoice_get([
                'id' => $invoice_id
            ]);

            $payment = $this->createInvoice($invoice);

            if (!$payment) {
                return '<div class="alert alert-danger">
                    Pagamento não pôde ser criado.
                </div>';
            }

            /**
             * URL boleto / checkout
             */
            $paymentUrl =
                $payment['create_request']['bank_slip']['url_slip']
                ?? $payment['create_request']['redirect_url']
                ?? $payment['create_request']['payment_url']
                ?? null;

            if (!$paymentUrl) {
                error_log('[PagHiper] URL não retornada: ' . json_encode($payment));

                return '<div class="alert alert-danger">
                    URL de pagamento não retornada pela API.
                </div>';
            }

            return "
            <div style='text-align:center; padding:30px;'>

                <a href='{$paymentUrl}'
                   class='btn btn-primary btn-lg'
                   style='padding:18px 50px; font-size:20px;'>

                    Pagar com PIX / Boleto

                </a>

                <p style='margin-top:15px; color:#666;'>
                    Redirecionando automaticamente em 3 segundos...
                </p>

                <script>
                    setTimeout(function () {
                        window.location.href = '{$paymentUrl}';
                    }, 3000);
                </script>

            </div>";

        } catch (Exception $e) {
            error_log('[PagHiper] ERRO getHtml(): ' . $e->getMessage());

            return '<div class="alert alert-danger">
                Erro interno ao processar pagamento.
            </div>';
        }
    }

    /**
     * Criar cobrança PIX + boleto
     */
    private function createInvoice($invoice): ?array
    {
        try {
            $invoiceId = $invoice['id'];
            $total = round((float)$invoice['total'], 2);

            if ($total < 1) {
                error_log('[PagHiper] Valor inválido: ' . $total);
                return null;
            }

            $email = $this->getEmail($invoice);
            $name = $this->getClientName($invoice);
            $document = $this->getDocument($invoice);
            $phone = $this->getPhone($invoice);
            $client = $this->getClientData($invoice);
            $description = $this->getInvoiceDescription($invoice);

            $notificationUrl =
                rtrim($this->di['tools']->url(''), '/')
                . '/ipn.php';

            $returnUrl = $this->di['url']->link(
                'invoice',
                ['id' => $invoice['hash']]
            );

            /**
             * Endpoint boleto + PIX
             */
            $endpoint = 'https://api.paghiper.com/transaction/create/';

            /**
             * IMPORTANTE:
             * Essa API usa FORM POST
             * e NÃO JSON
             */
             
            $payload = [
    'apiKey' => $this->config['api_key'],
    'token' => $this->config['token'],

    'order_id' => "INV_{$invoiceId}",
    'order_description' => $this->getInvoiceDescription($invoice),

    'payer_email' => $email,
    'payer_name' => $name,
    'payer_cpf_cnpj' => preg_replace('/\D/', '', $document),
    'payer_phone' => preg_replace('/\D/', '', $phone),
    'payer_street' => $client['address_1'] ?? '',
    'payer_number' => $client['address_2'] ?? 'S/N',
    'payer_district' => $client['state'] ?? '',
    'payer_city' => $client['city'] ?? '',
    'payer_state' => $client['state'] ?? '',
    'payer_zip_code' => preg_replace('/\D/', '', ($client['postcode'] ?? '')),
    'days_due_date' => $this->getDaysDueDate($invoice),
    'due_date' => date('d/m/Y', strtotime($invoice['due_at'])),

    'type_bank_slip' => 'boletoA4',

    'items' => [
        [
            'item_id' => '1',
            'description' => $this->getInvoiceDescription($invoice),
            'quantity' => 1,
            'price_cents' => (int) round($total * 100),
        ]
    ],

    'notification_url' => $notificationUrl,
    'return_url' => $returnUrl,
];

            $ch = curl_init($endpoint);

            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
            ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);

            $result = curl_exec($ch);
/**            
die(
    '<pre>' .
    "EMAIL: {$email}\n\n" .
    "NOME: {$name}\n\n" .
    "DOCUMENTO: {$document}\n\n" .
    "TELEFONE: {$phone}\n\n" .
    "DESCRIÇÃO: " . $this->getInvoiceDescription($invoice) . "\n\n" .
    "=============================\n\n" .
    "PAYLOAD:\n\n" .
    print_r($payload, true) .
    "\n\n=============================\n\n" .
    "HTTP CODE: " . curl_getinfo($ch, CURLINFO_HTTP_CODE) .
    "\n\nRESPOSTA API:\n\n" .
    $result .
    '</pre>'
);
*/

            if (curl_errno($ch)) {
                error_log('[PagHiper] CURL ERROR: ' . curl_error($ch));
            }

            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            curl_close($ch);

            error_log('[PagHiper] HTTP CODE: ' . $httpCode);
            error_log('[PagHiper] RESPONSE: ' . $result);

            if (
                $httpCode !== 200 &&
                $httpCode !== 201
            ) {
                return null;
            }

            $response = json_decode($result, true);

            if (!$response) {
                return null;
            }

            if (
                isset($response['create_request']['result']) &&
                $response['create_request']['result'] !== 'success'
            ) {
                error_log('[PagHiper] API rejeitou: ' . json_encode($response));
                return null;
            }

            return $response;

        } catch (Exception $e) {
            error_log(
                '[PagHiper] ERRO createInvoice(): '
                . $e->getMessage()
            );

            return null;
        }
    }

    /**
     * Webhook / IPN automático
     */
    public function processTransaction(
        $api_admin,
        $id,
        $data,
        $gateway_id
    ) {
        try {
            $post = $data['post'] ?? [];

            error_log(
                '[PagHiper] Webhook recebido: '
                . json_encode($post)
            );

            $transactionId =
                $post['transaction_id']
                ?? null;

            $status =
                $post['status']
                ?? null;

            $orderId =
                $post['order_id']
                ?? null;

            if (
                !$transactionId ||
                !$orderId
            ) {
                error_log('[PagHiper] Webhook inválido');
                return;
            }

            if (
                !preg_match(
                    '/^INV_(\d+)$/',
                    $orderId,
                    $match
                )
            ) {
                error_log(
                    '[PagHiper] Order ID inválido: '
                    . $orderId
                );
                return;
            }

            $invoiceId = (int)$match[1];

            /**
             * proteção contra duplicidade
             */
            try {
                $api_admin->invoice_transaction_get([
                    'txn_id' => (string)$transactionId
                ]);

                return;
            } catch (Exception $e) {
                // continuar
            }

            $invoice = $api_admin->invoice_get([
                'id' => $invoiceId
            ]);

            if ($invoice['status'] === 'paid') {
                return;
            }

            if ($status !== 'paid') {
                return;
            }

            /**
             * registrar transação
             */
            $api_admin->invoice_transaction_create([
                'invoice_id' => $invoiceId,
                'gateway_id' => $gateway_id,
                'txn_id' => (string)$transactionId,
                'amount' => $invoice['total'],
                'currency' => $invoice['currency'],
                'status' => 'processed',
                'type' => 'payment',
            ]);

            /**
             * marcar como pago
             */
            $api_admin->invoice_mark_as_paid([
                'id' => $invoiceId,
                'note' => "Pagamento confirmado PagHiper - {$transactionId}",
                'execute' => true,
            ]);

            error_log(
                '[PagHiper] SUCESSO: invoice paga e serviço ativado'
            );

        } catch (Exception $e) {
            error_log(
                '[PagHiper] ERRO processTransaction(): '
                . $e->getMessage()
            );
        }
    }

    /**
     * Email real do cliente
     */
private function getClientData($invoice): array
{
    try {
        $clientId =
            $invoice['client']['id']
            ?? $invoice['client_id']
            ?? null;

        if (!$clientId) {
            error_log('[PagHiper] Client ID não encontrado');
            return [];
        }

        /**
         * Busca o cliente REAL diretamente no FOSSBilling
         */
        $client = $this->di['api_admin']->client_get([
            'id' => $clientId
        ]);

        error_log('[PagHiper] Client carregado: ' . json_encode($client));

        return is_array($client) ? $client : [];

    } catch (Exception $e) {
        error_log('[PagHiper] Erro ao buscar client: ' . $e->getMessage());
        return [];
    }
}

private function getEmail($invoice): string
{
    $client = $this->getClientData($invoice);

    if (!empty($client['email'])) {
        return $client['email'];
    }

    return
        $invoice['buyer']['email']
        ?? $invoice['client']['email']
        ?? 'noreply@localhost';
}

private function getClientName($invoice): string
{
    $client = $this->getClientData($invoice);

    $personName = trim(
        ($client['first_name'] ?? '') . ' ' .
        ($client['last_name'] ?? '')
    );

    $companyName =
        $client['company']
        ?? $client['company_name']
        ?? $client['company_title']
        ?? '';

    /**
     * Se existir ambos → Nome + Empresa
     */
    if (!empty($personName) && !empty($companyName)) {
        return $personName . ' - ' . $companyName;
    }

    /**
     * Se existir apenas empresa
     */
    if (!empty($companyName)) {
        return $companyName;
    }

    /**
     * Se existir apenas nome
     */
    if (!empty($personName)) {
        return $personName;
    }

    /**
     * fallback invoice buyer
     */
    $fallback = trim(
        ($invoice['buyer']['first_name'] ?? '') . ' ' .
        ($invoice['buyer']['last_name'] ?? '')
    );

    if (!empty($fallback)) {
        return $fallback;
    }

    return 'Cliente';
}

private function getDocument($invoice): string
{
    $client = $this->getClientData($invoice);

    error_log('[PagHiper] CLIENT DATA: ' . json_encode($client));

    return
        $client['document_number']
        ?? $client['document']
        ?? $client['company_number']
        ?? $client['tax_number']
        ?? $client['cpf']
        ?? $client['cnpj']
        ?? $invoice['buyer']['document']
        ?? $invoice['client']['document']
        ?? '';
}

private function getPhone($invoice): string
{
    $client = $this->getClientData($invoice);

    if (!empty($client['phone'])) {
        return $client['phone'];
    }

    if (!empty($client['phone_cc'])) {
        return $client['phone_cc'];
    }

    return
        $invoice['buyer']['phone']
        ?? $invoice['client']['phone']
        ?? '';
}
private function getInvoiceDescription($invoice): string
{
    try {
        $descriptions = [];

        /**
         * FOSSBilling normalmente usa lines
         */
        if (!empty($invoice['lines']) && is_array($invoice['lines'])) {
            foreach ($invoice['lines'] as $line) {
                if (!empty($line['title'])) {
                    $descriptions[] = trim($line['title']);
                } elseif (!empty($line['description'])) {
                    $descriptions[] = trim($line['description']);
                }
            }
        }

        /**
         * fallback para items
         */
        if (empty($descriptions) && !empty($invoice['items'])) {
            foreach ($invoice['items'] as $item) {
                if (!empty($item['title'])) {
                    $descriptions[] = trim($item['title']);
                } elseif (!empty($item['description'])) {
                    $descriptions[] = trim($item['description']);
                }
            }
        }

        /**
         * fallback final
         */
        if (empty($descriptions)) {
            return "Fatura #{$invoice['nr']}";
        }

        /**
         * limita tamanho para evitar rejeição da API
         */
        $text = implode(' | ', $descriptions);

        return mb_substr($text, 0, 255);

    } catch (Exception $e) {
        error_log('[PagHiper] Erro getInvoiceDescription(): ' . $e->getMessage());
        return "Fatura #{$invoice['nr']}";
    }
}
private function getDaysDueDate($invoice): int
{
    try {
        $dueDate =
            $invoice['due_at']
            ?? $invoice['due_date']
            ?? null;

        if (!$dueDate) {
            return 3;
        }

        /**
         * calcular apenas pela data (sem horário)
         */
        $today = new DateTime(date('Y-m-d'));
        $due = new DateTime(date('Y-m-d', strtotime($dueDate)));

        $diff = $today->diff($due);
        $days = (int)$diff->format('%r%a');

        /**
         * mínimo 1 dia
         */
        if ($days < 1) {
            $days = 1;
        }

        /**
         * limite de segurança
         */
        if ($days > 365) {
            $days = 365;
        }

        error_log('[PagHiper] Days Due Date final: ' . $days);

        return $days;

    } catch (Exception $e) {
        error_log('[PagHiper] Erro getDaysDueDate(): ' . $e->getMessage());
        return 3;
    }
}
}
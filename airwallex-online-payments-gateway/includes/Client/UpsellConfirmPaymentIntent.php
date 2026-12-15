<?php
namespace Airwallex\Client;

use Airwallex\PayappsPlugin\CommonLibrary\Gateway\AWXClientAPI\PaymentIntent\Confirm;

class UpsellConfirmPaymentIntent extends Confirm
{
    private string $requestId;

    public function __construct($requestId)
    {
        $this->requestId = (string) $requestId;
    }

    protected function generateRequestId(): string
    {
        return $this->requestId;
    }
}

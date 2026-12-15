<?php

namespace Airwallex\Controllers;

defined( 'ABSPATH' ) || exit();

class ControllerFactory {
    private static ?QuoteController $quoteController = null;
    private static ?OrderController $orderController = null;
    private static ?PaymentConsentController $paymentConsentController = null;
    private static ?PaymentSessionController $paymentSessionController = null;
    private static ?ConnectionFlowController $connectionFlowController = null;
    private static ?AirwallexController $airwallexController = null;
    private static ?GatewaySettingsController $gatewaySettingsController = null;
    private static ?CheckoutFunnelController $checkoutFunnelController = null;

    /**
     * Get QuoteController instance
     * 
     * @return QuoteController
     */
    public static function createQuoteController(): QuoteController {
        if (self::$quoteController) {
            return self::$quoteController;
        }
        self::$quoteController = new QuoteController();
        return self::$quoteController;
    }

    /**
     * Set QuoteController instance
     * 
     * @param QuoteController $quoteController
     */
    public static function setQuoteController($quoteController): void {
        self::$quoteController = $quoteController;
    }

    /**
     * Get OrderController instance
     * 
     * @return OrderController
     */
    public static function createOrderController(): OrderController {
        if (self::$orderController) {
            return self::$orderController;
        }
        self::$orderController = new OrderController();
        return self::$orderController;
    }

    /**
     * Set OrderController instance
     * 
     * @param OrderController $orderController
     */
    public static function setOrderController($orderController): void {
        self::$orderController = $orderController;
    }

    /**
     * Get PaymentConsentController instance
     * 
     * @return PaymentConsentController
     */
    public static function createPaymentConsentController(): PaymentConsentController {
        if (self::$paymentConsentController) {
            return self::$paymentConsentController;
        }
        self::$paymentConsentController = new PaymentConsentController();
        return self::$paymentConsentController;
    }

    /**
     * Set PaymentConsentController instance
     * 
     * @param PaymentConsentController $paymentConsentController
     */
    public static function setPaymentConsentController($paymentConsentController): void {
        self::$paymentConsentController = $paymentConsentController;
    }

    /**
     * Get PaymentSessionController instance
     * 
     * @return PaymentSessionController
     */
    public static function createPaymentSessionController(): PaymentSessionController {
        if (self::$paymentSessionController) {
            return self::$paymentSessionController;
        }
        self::$paymentSessionController = new PaymentSessionController();
        return self::$paymentSessionController;
    }

    /**
     * Set PaymentSessionController instance
     * 
     * @param PaymentSessionController $paymentSessionController
     */
    public static function setPaymentSessionController($paymentSessionController): void {
        self::$paymentSessionController = $paymentSessionController;
    }

    /**
     * Get ConnectionFlowController instance
     * 
     * @return ConnectionFlowController
     */
    public static function createConnectionFlowController(): ConnectionFlowController {
        if (self::$connectionFlowController) {
            return self::$connectionFlowController;
        }
        self::$connectionFlowController = new ConnectionFlowController();
        return self::$connectionFlowController;
    }

    /**
     * Set ConnectionFlowController instance
     * 
     * @param ConnectionFlowController $connectionFlowController
     */
    public static function setConnectionFlowController($connectionFlowController): void {
        self::$connectionFlowController = $connectionFlowController;
    }

    /**
     * Get AirwallexController instance
     * 
     * @return AirwallexController
     */
    public static function createAirwallexController(): AirwallexController {
        if (self::$airwallexController) {
            return self::$airwallexController;
        }
        self::$airwallexController = new AirwallexController();
        return self::$airwallexController;
    }

    /**
     * Set AirwallexController instance
     * 
     * @param AirwallexController $airwallexController
     */
    public static function setAirwallexController($airwallexController): void {
        self::$airwallexController = $airwallexController;
    }

    /**
     * Get GatewaySettingsController instance
     * 
     * @return GatewaySettingsController
     */
    public static function createGatewaySettingsController(): GatewaySettingsController {
        if (self::$gatewaySettingsController) {
            return self::$gatewaySettingsController;
        }
        self::$gatewaySettingsController = new GatewaySettingsController();
        return self::$gatewaySettingsController;
    }

    /**
     * Set GatewaySettingsController instance
     * 
     * @param GatewaySettingsController $gatewaySettingsController
     */
    public static function setGatewaySettingsController($gatewaySettingsController): void {
        self::$gatewaySettingsController = $gatewaySettingsController;
    }

    /**
     * Get CheckoutFunnelController instance
     *
     * @return CheckoutFunnelController
     */
    public static function createCheckoutFunnelController(): CheckoutFunnelController {
        if ( self::$checkoutFunnelController ) {
            return self::$checkoutFunnelController;
        }
        self::$checkoutFunnelController = new CheckoutFunnelController();
        return self::$checkoutFunnelController;
    }
}

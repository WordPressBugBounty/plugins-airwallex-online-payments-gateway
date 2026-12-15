<?php

namespace Airwallex\Services;

defined( 'ABSPATH' ) || exit();

class ServiceFactory {
    private static ?CacheService $cacheService = null;
    private static ?LogService $logService = null;
    private static ?OrderService $orderService = null;
    private static ?WebhookService $webHookService = null;

    /**
     * @param string $salt
     * @return CacheService
     */
    public static function createCacheService( string $salt = '' ): CacheService {
        if ( self::$cacheService ) {
            return self::$cacheService;
        }
        return CacheService::getInstance();
    }

    /**
     * @param CacheService $cacheService
     */
    public static function setCacheService( CacheService $cacheService ): void {
        self::$cacheService = $cacheService;
    }

    /**
     * @return LogService
     */
    public static function createLogService(): LogService {
        if ( self::$logService ) {
            return self::$logService;
        }
        self::$logService = new LogService();
        return self::$logService;
    }

    /**
     * @param LogService $logService
     */
    public static function setLogService( LogService $logService ): void {
        self::$logService = $logService;
    }

    /**
     * @return OrderService
     */
    public static function createOrderService(): OrderService {
        if ( self::$orderService ) {
            return self::$orderService;
        }
        self::$orderService = new OrderService();
        return self::$orderService;
    }

    /**
     * @param OrderService $orderService
     */
    public static function setOrderService( OrderService $orderService ): void {
        self::$orderService = $orderService;
    }

    /**
     * @return WebhookService
     */
    public static function createWebHookService(): WebhookService {
        if ( self::$webHookService ) {
            return self::$webHookService;
        }
        self::$webHookService = new WebhookService();
        return self::$webHookService;
    }

    /**
     * @param WebhookService $webHookService
     */
    public static function setWebHookService( WebhookService $webHookService ): void {
        self::$webHookService = $webHookService;
    }
}
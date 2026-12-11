<?php

namespace Fatchip\FcKustom\Controller;

use Fatchip\FcKustom\Core\KustomShippingServiceOptions;
use Fatchip\FcKustom\Core\KustomUtils;
use InvalidArgumentException;
use OxidEsales\Eshop\Application\Controller\FrontendController;
use OxidEsales\Eshop\Core\Registry;
use Throwable;

/**
 * Minimal implementation of a Transport Management System API for Kustom's shipping assistant.
 * This is required to calculate shipping costs and options during Kustom Express checkout.
 */
class KustomShippingServiceController extends FrontendController
{
    private const AUTH_CONTENT_TYPE = 'application/vnd.klarna.shipping.auth-v1+json';
    private const OPTIONS_CONTENT_TYPE = 'application/vnd.klarna.shipping.get_options-v1+json';
    private const SELECT_SHIPMENT_CONTENT_TYPE = 'application/vnd.klarna.shipping.select_shipment-v1+json';
    private const GET_SHIPMENT_CONTENT_TYPE = 'application/vnd.klarna.shipping.get_shipment-v1+json';

    private string $responseContentType = 'application/json';

    private ?string $rawRequestBody = null;

    private string $currentRoute = '';

    public function init()
    {
        parent::init();

        $route = $this->getRoute();
        $this->currentRoute = $route;
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $this->rawRequestBody = (string) file_get_contents('php://input');

        $requestBody = json_decode($this->rawRequestBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($requestBody)) {
            $requestBody = $this->rawRequestBody;
        }
        KustomUtils::log('debug', 'TMS request', [
            'method' => $method,
            'route' => $route,
            'body' => $requestBody,
        ]);

        if ($route === '/auth') {
            $this->responseContentType = self::AUTH_CONTENT_TYPE;
        } elseif ($route === '/shippingoptions') {
            $this->responseContentType = self::OPTIONS_CONTENT_TYPE;
        } elseif ($route === '/shipment') {
            $this->responseContentType = self::SELECT_SHIPMENT_CONTENT_TYPE;
        } elseif (preg_match('#^/shipment/[^/]+$#', $route)) {
            $this->responseContentType = self::GET_SHIPMENT_CONTENT_TYPE;
        }

        try {
            if ($route === '/auth' && $method === 'POST') {
                $this->authenticate($this->readJsonBody());

                return;
            }

            if (!$this->isAuthorized()) {
                $this->sendResponse(401, null);

                return;
            }

            if ($route === '/shippingoptions' && $method === 'POST') {
                $this->getShippingOptions($this->readJsonBody());

                return;
            }

            if ($route === '/shipment' && $method === 'POST') {
                $this->createShipment($this->readJsonBody());

                return;
            }

            if (preg_match('#^/shipment/([^/]+)$#', $route, $matches) && $method === 'PUT') {
                $this->updateShipment(rawurldecode($matches[1]), $this->readJsonBody());

                return;
            }

            $this->sendResponse(404, null);
        } catch (InvalidArgumentException $exception) {
            $this->sendResponse(400, ['failure_reason' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            $message = 'KUSTOM TMS ' . $exception->getMessage();
            if (method_exists(Registry::class, 'getLogger')) {
                Registry::getLogger()->error($message, [$exception]);
            } else {
                error_log($message);
            }
            $this->sendResponse(500, ['failure_reason' => 'internal_error']);
        }
    }

    private function getRoute(): string
    {
        $route = (string) Registry::getRequest()->getRequestParameter('route');
        if ($route === '') {
            $route = (string) ($_SERVER['PATH_INFO'] ?? $_SERVER['ORIG_PATH_INFO'] ?? '');
        }

        $path = parse_url($route, PHP_URL_PATH);

        return '/' . trim((string) ($path ?: $route), '/');
    }

    private function authenticate(array $request): void
    {
        $identifier = (string) KustomUtils::getShopConfVar('sKustomTmsIdentifier');
        $key = (string) KustomUtils::getShopConfVar('sKustomTmsKey');
        $requestIdentifier = $request['identifier'] ?? null;
        $secret = is_array($request['secret'] ?? null) ? $request['secret'] : [];
        $nonce = $secret['nonce'] ?? null;
        $digest = $secret['digest'] ?? null;

        if (!is_string($requestIdentifier) || !is_string($nonce) || !is_string($digest)
            || $requestIdentifier === '' || $nonce === '' || $digest === ''
        ) {
            throw new InvalidArgumentException('identifier, secret.nonce and secret.digest are required.');
        }

        if ($identifier === '' || $key === '' || !hash_equals($identifier, $requestIdentifier)) {
            $this->sendResponse(401, null);

            return;
        }

        $expectedDigest = hash('sha256', $nonce . $key);
        if (!hash_equals(strtolower($expectedDigest), strtolower($digest))) {
            $this->sendResponse(401, null);

            return;
        }

        $token = $this->createToken($identifier, $key);
        $this->sendResponse(201, ['token' => $token]);
    }

    private function createToken(string $identifier, string $key): string
    {
        $header = $this->base64UrlEncode((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = $this->base64UrlEncode((string) json_encode([
            'sub' => $identifier,
            'iat' => time(),
            'exp' => time() + 3600,
        ]));
        $signature = hash_hmac('sha256', $header . '.' . $payload, $key, true);

        return $header . '.' . $payload . '.' . $this->base64UrlEncode($signature);
    }

    private function isAuthorized(): bool
    {
        $authorization = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (!preg_match('/^Bearer\s+(\S+)$/i', trim($authorization), $matches)) {
            return false;
        }

        $parts = explode('.', $matches[1]);
        if (count($parts) !== 3) {
            return false;
        }

        $header = json_decode($this->base64UrlDecode($parts[0]), true);
        $payload = json_decode($this->base64UrlDecode($parts[1]), true);
        $key = (string) KustomUtils::getShopConfVar('sKustomTmsKey');
        $identifier = (string) KustomUtils::getShopConfVar('sKustomTmsIdentifier');
        if ($key === '' || $identifier === '' || !is_array($header) || ($header['alg'] ?? null) !== 'HS256'
            || !is_array($payload) || !isset($payload['sub'], $payload['exp'])
            || !hash_equals($identifier, (string) $payload['sub']) || (int) $payload['exp'] <= time()
        ) {
            return false;
        }

        $signature = $this->base64UrlEncode(hash_hmac('sha256', $parts[0] . '.' . $parts[1], $key, true));

        return hash_equals($signature, $parts[2]);
    }

    /**
     * Identify available shipping options for basket and delivery address.
     */
    private function getShippingOptions(array $request): void
    {
        if (empty($request['session_id']) || !is_string($request['session_id'])) {
            throw new InvalidArgumentException('session_id is required.');
        }

        $options = oxNew(KustomShippingServiceOptions::class)->getShippingOptions($request);
        if (!$options) {
            $this->logEmptyShippingOptions($request);
        }

        $this->sendResponse(200, ['shipping_options' => $options]);
    }

    /**
     * The shipment is not reserved or stored anywhere, the call is only acknowledged so the checkout can complete.
     */
    private function createShipment(array $request): void
    {
        $shipmentId = Registry::getUtilsObject()->generateUId();
        $location = Registry::getConfig()->getShopSecureHomeUrl()
            . 'cl=KustomShippingService&route=' . rawurlencode('/shipment/' . $shipmentId);

        $this->sendResponse(201, $this->getShipmentResponse($shipmentId, $request), ['Location: ' . $location]);
    }

    /**
     * The shipment is not stored anywhere, the update is only acknowledged so the checkout can complete.
     */
    private function updateShipment(string $shipmentId, array $request): void
    {
        $this->sendResponse(200, $this->getShipmentResponse($shipmentId, $request));
    }

    private function getShipmentResponse(string $shipmentId, array $request): array
    {
        $selectedOption = is_array($request['selected_shipping_option'] ?? null)
            ? $request['selected_shipping_option']
            : [];
        $carrier = $selectedOption['carrier'] ?? null;

        return [
            'shipment_id' => $shipmentId,
            'selected_shipping_option' => [
                'carrier' => is_string($carrier) && $carrier !== '' ? $carrier : 'generic',
            ],
        ];
    }

    private function readJsonBody(): array
    {
        $decoded = json_decode($this->rawRequestBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new InvalidArgumentException('Request body must be a valid JSON object.');
        }

        return $decoded;
    }

    private function sendResponse(int $status, ?array $payload, array $headers = []): void
    {
        KustomUtils::log('debug', 'TMS response', [
            'status' => $status,
            'route' => $this->currentRoute,
            'payload' => $payload,
        ]);

        http_response_code($status);
        header('Content-Type: ' . $this->responseContentType);
        header('Cache-Control: no-store');
        foreach ($headers as $header) {
            header($header);
        }

        Registry::getUtils()->showMessageAndExit(
            $payload === null ? '' : (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }

    private function logEmptyShippingOptions(array $request): void
    {
        $message = 'No Kustom TMS shipping options are available for session ' . (string) ($request['session_id'] ?? '');
        if (method_exists(Registry::class, 'getLogger')) {
            Registry::getLogger()->warning($message);
        } else {
            error_log($message);
        }
    }
}

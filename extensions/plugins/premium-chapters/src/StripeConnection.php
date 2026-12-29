<?php

namespace KomaEngine\PremiumChapters;

use RuntimeException;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\AuthenticationException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\HttpClient\CurlClient;
use Stripe\Stripe;
use Stripe\StripeClient;

/**
 * Stripe clients for the site's own account, and the Settings page's
 * "Test connection". Stripe's error messages can quote part of a key, so
 * none is shown or logged; each failure gets a message of its own.
 */
final class StripeConnection
{
    public static function client(string $secretKey): StripeClient
    {
        // A page waits on these calls, so give up well before PHP would.
        $http = CurlClient::instance();
        $http->setConnectTimeout(10);
        $http->setTimeout(30);
        // KomaEngine sends no telemetry, so the SDK's request metrics to
        // Stripe are off too.
        Stripe::setEnableTelemetry(false);

        return new StripeClient([
            'api_key' => $secretKey,
            'app_info' => ['name' => 'KomaEngine Premium Chapters', 'url' => 'https://komaengine.com'],
        ]);
    }

    /**
     * Whether Stripe refused because it has no such object, as when the site
     * changed from test keys to live ones or to another account. Reading a
     * missing object answers 404; naming one in a request answers 400 with
     * the code `resource_missing`.
     */
    public static function isMissing(ApiErrorException $e): bool
    {
        return $e instanceof InvalidRequestException
            && ($e->getHttpStatus() === 404 || $e->getStripeCode() === 'resource_missing');
    }

    /** Report a Stripe failure by its kind only: Stripe's message can quote part of a key. */
    public static function report(string $doing, ApiErrorException $e): void
    {
        report(new RuntimeException('Premium Chapters could not '.$doing.' in Stripe: '.class_basename($e).' (HTTP '.($e->getHttpStatus() ?? 'none').').'));
    }

    /**
     * Read the account balance with the secret key, which any full secret
     * key may do, and report the mode Stripe answered in.
     *
     * @return array{ok: bool, message: string}
     */
    public function test(string $secretKey): array
    {
        if ($secretKey === '') {
            return ['ok' => false, 'message' => 'Add a secret key first.'];
        }

        try {
            $balance = self::client($secretKey)->balance->retrieve();
        } catch (AuthenticationException) {
            return ['ok' => false, 'message' => 'Stripe did not accept the secret key. Copy it again from the Stripe Dashboard.'];
        } catch (PermissionException) {
            return ['ok' => false, 'message' => 'Stripe accepted the key but it cannot read the account balance. Use a secret key, or a restricted key that may.'];
        } catch (ApiConnectionException) {
            return ['ok' => false, 'message' => 'Could not reach Stripe. Check that this server can make outgoing HTTPS requests.'];
        } catch (ApiErrorException $e) {
            return ['ok' => false, 'message' => 'Stripe returned an error'.($e->getHttpStatus() ? ' (HTTP '.$e->getHttpStatus().')' : '').'. Try again in a moment.'];
        }

        return ['ok' => true, 'message' => $balance->livemode
            ? 'Connected to Stripe in live mode. Real payments will be taken.'
            : 'Connected to Stripe in test mode. No real payments will be taken.'];
    }
}

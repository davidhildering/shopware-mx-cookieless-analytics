<?php declare(strict_types=1);

namespace Mxcoan\Subscriber;

use Shopware\Core\Checkout\Cart\Order\CartConvertedEvent;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Storefront\Page\Checkout\Confirm\CheckoutConfirmPageLoadedEvent;
use Shopware\Storefront\Page\Checkout\Register\CheckoutRegisterPageLoadedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Connects an order to the visit it came from, so MetriXs can show the source
 * of a sale. The order is reported when it is paid (OrderPaidSubscriber), often
 * by the payment provider, without the visitor being there.
 *
 * A random code in the shop's own session goes to the checkout page, where the
 * visitor's browser sends it along (meta.html.twig), and is saved with the
 * order. Nothing is stored on the visitor's device.
 *
 * Like all of this plugin: a failure may never break the checkout.
 */
class CheckoutVisitSubscriber implements EventSubscriberInterface
{
    /** customFields key on the order. */
    public const FIELD = '_mxcoan_visit';

    private const SESSION_KEY = 'mxcoan_visit';

    private RequestStack $requestStack;

    public function __construct(RequestStack $requestStack)
    {
        $this->requestStack = $requestStack;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CheckoutRegisterPageLoadedEvent::class => 'onCheckoutPage',
            CheckoutConfirmPageLoadedEvent::class => 'onCheckoutPage',
            CartConvertedEvent::class => 'onCartConverted',
        ];
    }

    public function onCheckoutPage(CheckoutRegisterPageLoadedEvent|CheckoutConfirmPageLoadedEvent $event): void
    {
        try {
            $page = $event->getPage();
            $page->addExtension('mxcoanVisit', new ArrayStruct([
                'total' => $page->getCart()->getPrice()->getTotalPrice(),
                'currency' => $event->getSalesChannelContext()->getCurrency()->getIsoCode(),
                'visit' => $this->code(true),
            ]));
        } catch (\Throwable $e) {
            // No statistics for this checkout.
        }
    }

    public function onCartConverted(CartConvertedEvent $event): void
    {
        try {
            $code = $this->code(false);
            if ($code === '') {
                return; // order made in the administration or through the API
            }
            $order = $event->getConvertedCart();
            $order['customFields'] = array_merge($order['customFields'] ?? [], [self::FIELD => $code]);
            $event->setConvertedCart($order);
        } catch (\Throwable $e) {
            // The order goes on without its visit.
        }
    }

    /** Letters only: digits could be taken for a card number. */
    private function code(bool $create): string
    {
        $request = $this->requestStack->getMainRequest();
        if ($request === null || !$request->hasSession()) {
            return '';
        }
        $session = $request->getSession();
        $code = (string) $session->get(self::SESSION_KEY, '');
        if ($code === '' && $create) {
            $code = strtr(bin2hex(random_bytes(16)), '0123456789abcdef', 'abcdefghijklmnop');
            $session->set(self::SESSION_KEY, $code);
        }

        return $code;
    }
}

"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { BACKEND_BASE_URL } from "@/lib/api";
import Link from "next/link";
import {
  CircleAlert,
  CircleCheck,
  CircleX,
  Clock3,
  LoaderCircle,
  Smartphone,
} from "lucide-react";
import { useRouter } from "next/navigation";

import {
  clearPendingPayment,
  getPendingPayment,
  savePendingPayment,
} from "@/lib/paymentSession";
import { useCartStore } from "@/store/cartStore";

type PaymentStatus =
  | "checking"
  | "paid"
  | "pending"
  | "failed"
  | "reversed"
  | "unavailable"
  | "not_initialized"
  | "requires_attention";

type VerificationResponse = {
  success?: boolean;
  message?: string;
  data?: {
    status?: string;
    order_number?: string;
  };
};

export default function PaymentReturnPage() {
  const router = useRouter();
  const [cancelling, setCancelling] = useState(false);
  const cancellationInProgress = useRef(false);
  const [status, setStatus] = useState<PaymentStatus>("checking");
  const [orderNumber, setOrderNumber] = useState("");
  const [message, setMessage] = useState("");
  const [retrying, setRetrying] = useState(false);
  const [retryPhone, setRetryPhone] = useState("");
  const [retryAllowed, setRetryAllowed] = useState(false);
  const retryInProgress = useRef(false);
  const [pollingActive, setPollingActive] = useState(true);

  const verificationInProgress = useRef(false);
  const pollingStartedAt = useRef(Date.now());

  const verifyPayment = useCallback(async () => {
    if (
      verificationInProgress.current ||
      retryInProgress.current ||
      cancellationInProgress.current
    ) return;

    setRetryAllowed(false);

    const payment = getPendingPayment();

    if (!payment) {
      setStatus("unavailable");
      setMessage(
        "We couldn't find your payment session in this browser."
      );
      return;
    }

    verificationInProgress.current = true;

    setOrderNumber(payment.orderNumber);
    setMessage("");

    try {
      const apiUrl = BACKEND_BASE_URL;

      const authorization = {
        order_number: payment.orderNumber,
        payment_access_token: payment.paymentAccessToken,
      };

      // Recover an interrupted cancellation before
      // presenting any payment retry options.
      const confirmationResponse = await fetch(
        `${apiUrl}/api/orders/confirmation`,
        {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
          },
          body: JSON.stringify(authorization),
          cache: "no-store",
        }
      );

      const confirmation = await confirmationResponse.json();

      if (
        !confirmationResponse.ok ||
        confirmation?.success !== true ||
        confirmation?.data?.order_number !== payment.orderNumber
      ) {
        throw new Error(
          "Your order status could not be confirmed. Please check again."
        );
      }

      if (confirmation.data.order_status === "cancelled") {
        setStatus("requires_attention");
        setRetryAllowed(false);

        if (
          payment.provider !== "marzpay" ||
          confirmation.data.payment_method !== "mobile_money" ||
          confirmation.data.payment_status !== "pending"
        ) {
          setMessage(
            "This order has been cancelled. Please contact support to resolve its payment status."
          );
          return;
        }

        const cancellationResponse = await fetch(
          `${apiUrl}/api/payments/cancel-order`,
          {
            method: "POST",
            headers: {
              "Content-Type": "application/json",
              Accept: "application/json",
            },
            body: JSON.stringify(authorization),
            cache: "no-store",
          }
        );

        const cancellation = await cancellationResponse.json();

        if (
          !cancellationResponse.ok ||
          cancellation?.success !== true ||
          cancellation?.data?.order_number !== payment.orderNumber ||
          cancellation?.data?.order_status !== "cancelled"
        ) {
          setMessage(
            "Your order is cancelled, but its previous payment must be resolved before continuing. Please check again or contact support."
          );
          return;
        }

        const currentPayment = getPendingPayment();

        if (
          !currentPayment ||
          currentPayment.orderNumber !== payment.orderNumber ||
          currentPayment.paymentAccessToken !==
            payment.paymentAccessToken
        ) {
          setMessage(
            "Your payment session has changed. Please check your order status."
          );
          return;
        }

        clearPendingPayment();
        router.replace("/checkout");
        return;
      }

      const response = await fetch(
        `${apiUrl}/api/payments/verify`,
        {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
          },
          body: JSON.stringify({
            order_number: payment.orderNumber,
            payment_access_token: payment.paymentAccessToken,
          }),
          cache: "no-store",
        }
      );

      const data: VerificationResponse = await response.json();

      if (
        response.status === 404 &&
        data.success === false &&
        data.message === "No initialized online payment found." &&
        payment.provider === "marzpay"
      ) {
        setStatus("not_initialized");
        setRetryPhone(payment.paymentPhoneNumber ?? "");
        setRetryAllowed(true);
        return;
      }

      if (response.status === 409) {
        setStatus("requires_attention");
        setRetryAllowed(false);
        setMessage(
          "Your previous payment must be resolved before another payment can be requested."
        );
        return;
      }

      if (!response.ok || !data.success) {
        throw new Error(
          data.message || "Payment verification is temporarily unavailable."
        );
      }

      if (data.data?.order_number !== payment.orderNumber) {
        throw new Error("The verified order number did not match.");
      }

      const verifiedStatus = data.data?.status;

      if (
        verifiedStatus !== "paid" &&
        verifiedStatus !== "pending" &&
        verifiedStatus !== "failed" &&
        verifiedStatus !== "reversed"
      ) {
        throw new Error("The payment provider returned an unknown status.");
      }

      setStatus(verifiedStatus);

      if (
        verifiedStatus === "failed" &&
        payment.provider === "marzpay"
      ) {
        setRetryAllowed(true);
        setRetryPhone(payment.paymentPhoneNumber ?? "");
      }

      if (verifiedStatus === "paid") {
        const currentPayment = getPendingPayment();

        if (
          !currentPayment ||
          currentPayment.orderNumber !== payment.orderNumber ||
          currentPayment.paymentAccessToken !==
            payment.paymentAccessToken
        ) {
          setMessage(
            "Payment confirmed, but your payment session has changed. Please track your order."
          );
          return;
        }

        sessionStorage.setItem(
          "jsb_order_confirmation",
          JSON.stringify({
            orderNumber: payment.orderNumber,
            paymentAccessToken: payment.paymentAccessToken,
          })
        );

        let purchasedItems: {
          variantId: number;
          quantity: number;
        }[] = [];

        try {
          const checkout: unknown = JSON.parse(
            payment.checkoutFingerprint
          );

          if (
            typeof checkout !== "object" ||
            checkout === null ||
            !("items" in checkout) ||
            !Array.isArray(checkout.items)
          ) {
            throw new Error("Invalid checkout items.");
          }

          purchasedItems = checkout.items.map((item: unknown) => {
            if (
              typeof item !== "object" ||
              item === null ||
              !("variant_id" in item) ||
              !("quantity" in item) ||
              typeof item.variant_id !== "number" ||
              typeof item.quantity !== "number" ||
              !Number.isSafeInteger(item.variant_id) ||
              item.variant_id <= 0 ||
              !Number.isSafeInteger(item.quantity) ||
              item.quantity <= 0
            ) {
              throw new Error("Invalid purchased item.");
            }

            return {
              variantId: item.variant_id,
              quantity: item.quantity,
            };
          });

          if (purchasedItems.length === 0) {
            throw new Error("No purchased items found.");
          }
        } catch {
          setMessage(
            "Payment confirmed, but we could not update your cart automatically."
          );
          return;
        }

        useCartStore
          .getState()
          .removePurchasedItems(payment.orderNumber, purchasedItems);

        clearPendingPayment();

        router.replace(
          `/order-success?order=${encodeURIComponent(payment.orderNumber)}`
        );
      }
    } catch (error) {
      setStatus("unavailable");
      setMessage(
        error instanceof Error
          ? error.message
          : "We could not verify your payment right now."
      );
    } finally {
      verificationInProgress.current = false;
    }
  }, [router]);

  const retryPayment = useCallback(async () => {
    if (
      (status !== "failed" &&
        status !== "not_initialized") ||
      !retryAllowed ||
      retryInProgress.current ||
      verificationInProgress.current ||
      cancellationInProgress.current
    ) return;

    const payment = getPendingPayment();

    if (
      !payment ||
      payment.provider !== "marzpay" ||
      payment.orderNumber !== orderNumber
    ) {
      setRetryAllowed(false);
      setMessage("Please verify your existing payment first.");
      return;
    }

    const rawPhone = retryPhone.trim();

    if (!/^\+?[0-9\s()-]+$/.test(rawPhone)) {
      setMessage("Please enter a valid Mobile Money number.");
      return;
    }

    let digits = rawPhone.replace(/\D/g, "");

    if (/^0[37][0-9]{8}$/.test(digits)) {
      digits = "256" + digits.slice(1);
    } else if (/^[37][0-9]{8}$/.test(digits)) {
      digits = "256" + digits;
    }

    if (!/^256[37][0-9]{8}$/.test(digits)) {
      setMessage("Please enter a valid Ugandan Mobile Money number.");
      return;
    }

    const phone = "+" + digits;

    retryInProgress.current = true;
    setRetrying(true);
    setRetryAllowed(false);
    setMessage("");
    setStatus("checking");

    try {
      const currentPayment = getPendingPayment();

      if (
        !currentPayment ||
        currentPayment.orderNumber !== payment.orderNumber ||
        currentPayment.paymentAccessToken !== payment.paymentAccessToken
      ) {
        throw new Error("The payment session has changed.");
      }

      savePendingPayment({
        ...currentPayment,
        provider: "marzpay",
        paymentPhoneNumber: phone,
      });

      const response = await fetch(
        `${BACKEND_BASE_URL}/api/payments/initialize`,
        {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
          },
          body: JSON.stringify({
            order_number: payment.orderNumber,
            payment_access_token: payment.paymentAccessToken,
            payment_phone_number: phone,
          }),
          cache: "no-store",
        }
      );

      const data = await response.json();
      const result = data?.data;

      if (
        !response.ok ||
        data?.success !== true ||
        result?.provider !== "marzpay" ||
        result?.requires_redirect !== false ||
        !["pending", "paid", "failed"].includes(result?.status)
      ) {
        throw new Error(
          "The payment request could not be confirmed."
        );
      }
    } catch {
      // An uncertain initialization must never trigger
      // another payment automatically.
    } finally {
      retryInProgress.current = false;
      setRetrying(false);
      pollingStartedAt.current = Date.now();
      setPollingActive(true);
    }

    // Independently verify even when initialization fails.
    await verifyPayment();
  }, [
    status,
    retryAllowed,
    retryPhone,
    orderNumber,
    verifyPayment,
  ]);

  const cancelOrder = useCallback(async () => {
    if (
      (status !== "failed" &&
        status !== "not_initialized") ||
      !retryAllowed ||
      cancellationInProgress.current ||
      verificationInProgress.current ||
      retryInProgress.current
    ) return;

    const payment = getPendingPayment();

    if (
      !payment ||
      payment.provider !== "marzpay" ||
      payment.orderNumber !== orderNumber
    ) {
      setMessage(
        "Please verify your existing payment first."
      );
      return;
    }

    const confirmed = window.confirm(
      "Cancel this order and return to checkout? Your cart and delivery details will be retained."
    );

    if (!confirmed) return;

    cancellationInProgress.current = true;
    setCancelling(true);
    setRetryAllowed(false);
    setMessage("");

    try {
      const response = await fetch(
        `${BACKEND_BASE_URL}/api/payments/cancel-order`,
        {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
          },
          body: JSON.stringify({
            order_number: payment.orderNumber,
            payment_access_token:
              payment.paymentAccessToken,
          }),
          cache: "no-store",
        }
      );

      const data = await response.json();

      if (
        !response.ok ||
        data?.success !== true ||
        data?.data?.order_number !== payment.orderNumber ||
        data?.data?.order_status !== "cancelled"
      ) {
        throw new Error(
          data?.message ||
            "Order cancellation could not be confirmed."
        );
      }

      const currentPayment = getPendingPayment();

      if (
        !currentPayment ||
        currentPayment.orderNumber !== payment.orderNumber ||
        currentPayment.paymentAccessToken !==
          payment.paymentAccessToken
      ) {
        throw new Error(
          "Your payment session has changed. Please check your order status."
        );
      }

      clearPendingPayment();

      router.replace("/checkout");
    } catch (error) {
      setStatus("requires_attention");

      setMessage(
        error instanceof Error
          ? error.message
          : "Cancellation could not be confirmed. Please check your order again."
      );
    } finally {
      cancellationInProgress.current = false;
      setCancelling(false);
    }
  }, [status, retryAllowed, orderNumber, router]);

  useEffect(() => {
    pollingStartedAt.current = Date.now();
    void verifyPayment();
  }, [verifyPayment]);

  useEffect(() => {
    if (
      status !== "pending" ||
      !pollingActive ||
      retrying
    ) {
      return;
    }

    const timer = window.setInterval(() => {
      if (Date.now() - pollingStartedAt.current >= 120000) {
        setPollingActive(false);
        return;
      }

      void verifyPayment();
    }, 5000);

    return () => window.clearInterval(timer);
  }, [status, pollingActive, retrying, verifyPayment]);

  const content = {
    checking: {
      icon: LoaderCircle,
      title: "Verifying Payment",
      description:
        "Please wait while we check your payment.",
    },
    paid: {
      icon: CircleCheck,
      title: "Payment Successful!",
      description:
        "Your payment has been verified successfully.",
    },
    pending: {
      icon: Clock3,
      title: "Awaiting Payment",
      description:
        "Approve the Mobile Money request on your phone using your PIN. Do not make another payment while this one is processing.",
    },
    failed: {
      icon: CircleX,
      title: "Payment Unsuccessful",
      description:
        "Your Mobile Money payment failed. Your order has not been confirmed as paid.",
    },
    reversed: {
      icon: CircleAlert,
      title: "Payment Reversed",
      description:
        "Your payment was reversed. Contact support before paying again.",
    },
    not_initialized: {
      icon: Smartphone,
      title: "Complete Your Payment",
      description:
        "Your order is saved. Confirm your Mobile Money number to request payment.",
    },
    requires_attention: {
      icon: CircleAlert,
      title: "Payment Requires Attention",
      description:
        "Check your payment status or contact support with your order number. Do not pay again until resolved.",
    },
    unavailable: {
      icon: CircleAlert,
      title: "Payment Not Confirmed",
      description:
        "Please check your order status before attempting another payment.",
    },
  }[status];

  const StatusIcon = content.icon;

  return (
    <main className="bg-background text-text-main">
      <section className="relative isolate flex min-h-[calc(100svh-180px)] items-center justify-center overflow-hidden px-4 py-6 sm:py-8">

        {/* Decorative background patterns */}
        <div
          aria-hidden="true"
          className="pointer-events-none absolute inset-0 overflow-hidden"
        >
          {/* Subtle dotted texture */}
          <div
            className="absolute inset-0 text-brand-navy opacity-[0.035]"
            style={{
              backgroundImage:
                "radial-gradient(currentColor 1px, transparent 1px)",
              backgroundSize: "24px 24px",
            }}
          />

          {/* Upper-left navy rings */}
          <div className="absolute -left-44 -top-48 h-[420px] w-[420px] opacity-[0.035] sm:opacity-[0.06]">
            <div className="absolute inset-0 rounded-full border-[28px] border-brand-navy" />
            <div className="absolute inset-[55px] rounded-full border-[22px] border-brand-navy" />
            <div className="absolute inset-[105px] rounded-full border-[16px] border-brand-navy" />
          </div>

          {/* Lower-right yellow rings */}
          <div className="absolute -bottom-48 -right-40 h-[440px] w-[440px] opacity-[0.12] sm:opacity-[0.22]">
            <div className="absolute inset-0 rounded-full border-[32px] border-brand-yellow" />
            <div className="absolute inset-[60px] rounded-full border-[24px] border-brand-yellow" />
            <div className="absolute inset-[115px] rounded-full border-[18px] border-brand-yellow" />
          </div>
        </div>

        <div className="relative z-10 w-full max-w-xl rounded-[1.75rem] border border-border-soft bg-surface px-5 py-6 text-center sm:px-8">
          <div className="mx-auto inline-flex rounded-full bg-brand-yellow px-4 py-2 text-xs font-bold uppercase tracking-widest text-brand-navy">
            Josh Slumber Bliss
          </div>

          <div
            className="mx-auto mt-4 flex h-14 w-14 items-center justify-center rounded-full bg-brand-yellow text-brand-navy"
            aria-hidden="true"
          >
            <StatusIcon
              size={30}
              strokeWidth={1.8}
              className={status === "checking" ? "animate-spin" : ""}
            />
          </div>

          <h1 className="mt-4 text-2xl font-bold text-brand-navy">
            {content.title}
          </h1>

          <p className="mt-3 text-sm leading-6 text-text-muted sm:text-base">
            {content.description}
          </p>

          {orderNumber && (
            <div className="mt-6 rounded-2xl border border-border-soft bg-background p-4">
              <p className="text-xs font-semibold uppercase tracking-wider text-text-muted">
                Order Number
              </p>
              <p className="mt-2 break-all text-lg font-bold text-brand-navy">
                {orderNumber}
              </p>
            </div>
          )}

          {message && (
            <p
              role="alert"
              className="mt-3 text-sm leading-5 text-danger"
            >
              {message}
            </p>
          )}

          {status === "paid" && (
            <p className="mt-5 text-sm leading-6 text-text-muted">
              Thank you for shopping with us. You can track your
              order using your phone number.
            </p>
          )}

          {status === "pending" && (
            <div
              role="status"
              className="mt-6 rounded-xl border border-border-soft bg-background p-4"
            >
              {pollingActive && (
                <div className="mx-auto mb-3 h-6 w-6 animate-spin rounded-full border-4 border-brand-navy/20 border-t-brand-navy" />
              )}

              <p className="text-sm font-semibold text-brand-navy">
                {pollingActive
                  ? "Automatically checking payment status..."
                  : "Automatic payment checking has paused."}
              </p>

              <p className="mt-2 text-xs leading-5 text-text-muted">
                {pollingActive
                  ? "Please keep this page open while completing your payment."
                  : "You can manually check your payment status below."}
              </p>
            </div>
          )}

          {status === "checking" && (
            <span role="status" className="sr-only">
              Verifying payment
            </span>
          )}

          {(status === "failed" ||
            status === "not_initialized") && retryAllowed && (
            <div className="mt-6 rounded-2xl border border-border-soft bg-background p-4 text-left">
              <label
                htmlFor="retry-payment-phone"
                className="text-sm font-bold text-brand-navy"
              >
                Mobile Money Number
              </label>

              <input
                id="retry-payment-phone"
                type="tel"
                inputMode="tel"
                autoComplete="tel"
                maxLength={30}
                value={retryPhone}
                disabled={retrying || cancelling}
                onChange={(event) =>
                  setRetryPhone(event.target.value)
                }
                placeholder="07XXXXXXXX"
                className="mt-2 w-full rounded-xl border border-border-soft bg-surface px-4 py-3 text-sm text-text-main outline-none focus:border-brand-navy"
              />

              <p className="mt-2 text-xs leading-5 text-text-muted">
                Use the same number or enter another MTN
                MoMo or Airtel Money number. Your existing
                order will be retained.
              </p>
            </div>
          )}

          <div className="mt-5 flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:justify-center">
            {(status === "failed" ||
            status === "not_initialized") && retryAllowed && (
              <button
                type="button"
                onClick={() => void retryPayment()}
                disabled={retrying || cancelling}
                className="flex min-h-12 items-center justify-center whitespace-nowrap rounded-full bg-brand-yellow px-7 font-bold text-brand-navy transition hover:brightness-95 disabled:cursor-not-allowed disabled:opacity-60"
              >
                {retrying
                  ? "Requesting Payment..."
                  : status === "not_initialized"
                    ? "Request Payment"
                    : "Retry Payment"}
              </button>
            )}

            {(status === "failed" ||
              status === "not_initialized" ||
              status === "requires_attention" ||
              status === "pending" ||
              (status === "unavailable" && getPendingPayment() !== null)) && (
              <button
                type="button"
                onClick={() => void verifyPayment()}
                disabled={cancelling || retrying}
                className="flex min-h-12 items-center justify-center whitespace-nowrap rounded-full bg-brand-yellow px-7 font-bold text-brand-navy transition hover:brightness-95"
              >
                Check Payment Again
              </button>
            )}

            <Link
              href="/my-orders"
              className="flex min-h-12 items-center justify-center whitespace-nowrap rounded-full bg-brand-yellow px-7 font-bold text-brand-navy transition hover:brightness-95"
            >
              Track My Order
            </Link>

            <Link
              href="/"
              className="flex min-h-12 items-center justify-center whitespace-nowrap rounded-full border-2 border-brand-navy px-7 font-bold text-brand-navy transition hover:bg-brand-navy hover:text-white"
            >
              Back to Home
            </Link>
          </div>

          {(((status === "failed" ||
            status === "not_initialized") && retryAllowed) ||
            cancelling) && (
            <div className="mt-6 border-t border-border-soft pt-6">
              <p className="text-sm leading-6 text-text-muted">
                Want to change your order or use Cash on Delivery
                instead?
              </p>

              <button
                type="button"
                onClick={() => void cancelOrder()}
                disabled={cancelling || retrying}
                className="mt-3 flex min-h-12 w-full items-center justify-center rounded-full border border-brand-navy px-5 text-sm font-bold text-brand-navy transition hover:bg-background disabled:cursor-not-allowed disabled:opacity-60"
              >
                {cancelling
                  ? "Cancelling Order..."
                  : "Cancel Order & Return to Checkout"}
              </button>

              <p className="mt-2 text-xs leading-5 text-text-muted">
                Your cart and delivery details will be retained.
              </p>
            </div>
          )}

          {status !== "paid" && status !== "checking" && status !== "unavailable" && (
            <p className="mt-4 text-xs leading-5 text-text-muted">
              A payment request alone does not confirm payment.
            </p>
          )}
        </div>
      </section>
    </main>
  );
}

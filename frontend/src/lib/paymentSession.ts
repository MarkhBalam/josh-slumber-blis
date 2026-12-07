export const PAYMENT_SESSION_KEY = "jsb_pending_pesapal_payment";

export type PendingPaymentSession = {
  orderNumber: string;
  paymentAccessToken: string;
  checkoutFingerprint: string;
  provider?: "pesapal" | "marzpay";
  paymentPhoneNumber?: string;
};

function parsePayment(
  raw: string | null
): PendingPaymentSession | null {
  if (!raw) return null;

  try {
    const value = JSON.parse(raw);

    if (
      typeof value !== "object" ||
      value === null ||
      typeof value.orderNumber !== "string" ||
      !value.orderNumber.trim() ||
      typeof value.paymentAccessToken !== "string" ||
      typeof value.checkoutFingerprint !== "string" ||
      !/^[a-fA-F0-9]{64}$/.test(value.paymentAccessToken)
    ) {
      return null;
    }

    const checkout = JSON.parse(value.checkoutFingerprint);

    if (
      !checkout ||
      !Array.isArray(checkout.items) ||
      checkout.items.length === 0 ||
      !checkout.items.every(
        (item: any) =>
          item &&
          Number.isSafeInteger(item.variant_id) &&
          item.variant_id > 0 &&
          Number.isSafeInteger(item.quantity) &&
          item.quantity > 0
      )
    ) {
      return null;
    }

    return {
      orderNumber: value.orderNumber,
      paymentAccessToken: value.paymentAccessToken,
      checkoutFingerprint: JSON.stringify({
        items: checkout.items.map(
          (item: { variant_id: number; quantity: number }) => ({
            variant_id: item.variant_id,
            quantity: item.quantity,
          })
        ),
      }),
      provider:
        value.provider === "pesapal" ||
        value.provider === "marzpay"
          ? value.provider
          : undefined,
      paymentPhoneNumber:
        typeof value.paymentPhoneNumber === "string"
          ? value.paymentPhoneNumber
          : undefined,
    };
  } catch {
    return null;
  }
}

export function savePendingPayment(
  payment: PendingPaymentSession
): void {
  const validated = parsePayment(JSON.stringify(payment));

  if (!validated) {
    throw new Error("Invalid payment session.");
  }

  const existing = getPendingPayment();

  if (
    existing &&
    (
      existing.orderNumber !== validated.orderNumber ||
      existing.paymentAccessToken !== validated.paymentAccessToken
    )
  ) {
    throw new Error(
      "Another unfinished payment must be resolved first."
    );
  }

  localStorage.setItem(
    PAYMENT_SESSION_KEY,
    JSON.stringify(validated)
  );

  sessionStorage.removeItem(PAYMENT_SESSION_KEY);
}

export function getPendingPayment(): PendingPaymentSession | null {
  if (typeof window === "undefined") return null;

  try {
    const persistent = parsePayment(
      localStorage.getItem(PAYMENT_SESSION_KEY)
    );

    if (persistent) return persistent;

    const legacy = parsePayment(
      sessionStorage.getItem(PAYMENT_SESSION_KEY)
    );

    if (legacy) {
      localStorage.setItem(
        PAYMENT_SESSION_KEY,
        JSON.stringify(legacy)
      );

      sessionStorage.removeItem(PAYMENT_SESSION_KEY);
    }

    return legacy;
  } catch {
    try {
      return parsePayment(
        sessionStorage.getItem(PAYMENT_SESSION_KEY)
      );
    } catch {
      return null;
    }
  }
}

export function clearPendingPayment(): void {
  sessionStorage.removeItem(PAYMENT_SESSION_KEY);
  localStorage.removeItem(PAYMENT_SESSION_KEY);
}

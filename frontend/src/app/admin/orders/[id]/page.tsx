"use client";

import { useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { BACKEND_BASE_URL } from "@/lib/api";
import { useParams, useRouter } from "next/navigation";

const API_URL = BACKEND_BASE_URL;

type ProductImage = {
  id: number;
  image_path: string;
  is_primary: boolean;
};

type OrderItem = {
  id: number;
  product_id: number;
  product_variant_id: number;
  product_name: string;
  variant_name: string;
  quantity: number;
  unit_price: string;
  subtotal: string;

  product: {
    id: number;
    name: string;
    slug: string;
    images: ProductImage[];
  } | null;

  variant: {
    id: number;
    label: string;
    size_label: string | null;
    price: string;
  } | null;
};

type Order = {
  id: number;
  order_number: string;

  customer_name: string;
  phone: string;
  email: string | null;

  delivery_address: string;
  district: string;
  delivery_notes: string | null;

  subtotal: string;
  delivery_fee: string;
  total: string;

  payment_method: string;
  payment_status: string;
  order_status: string;

  created_at: string;
  updated_at: string;

  confirmed_at: string | null;
  out_for_delivery_at: string | null;
  delivered_at: string | null;
  cancelled_at: string | null;
  paid_at: string | null;

  items: OrderItem[];
};

const ORDER_STATUSES = [
  {
    value: "pending",
    label: "Pending",
  },
  {
    value: "confirmed",
    label: "Confirmed",
  },
  {
    value: "processing",
    label: "Processing",
  },
  {
    value: "out_for_delivery",
    label: "Out for Delivery",
  },
  {
    value: "delivered",
    label: "Delivered",
  },
  {
    value: "cancelled",
    label: "Cancelled",
  },
];

const PAYMENT_STATUSES = [
  {
    value: "pending",
    label: "Pending",
  },
  {
    value: "paid",
    label: "Paid",
  },
  {
    value: "failed",
    label: "Failed",
  },
  {
    value: "refunded",
    label: "Refunded",
  },
];

function formatPrice(price: string | number) {
  return `UGX ${Number(price).toLocaleString("en-UG")}`;
}

function formatDate(date: string) {
  return new Intl.DateTimeFormat("en-UG", {
    day: "numeric",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  }).format(new Date(date));
}

function formatText(value: string) {
  return value
    .split("_")
    .map(
      (word) =>
        word.charAt(0).toUpperCase() + word.slice(1)
    )
    .join(" ");
}

function formatPaymentMethod(method: string) {
  switch (method) {
    case "cash_on_delivery":
      return "Cash on Delivery";

    case "mobile_money":
      return "Mobile Money";

    case "mtn_mobile_money":
      return "MTN Mobile Money";

    case "airtel_money":
      return "Airtel Money";

    case "bank_transfer":
      return "Bank Transfer";

    case "card":
      return "Card";

    default:
      return formatText(method);
  }
}

function getProductImage(item: OrderItem) {
  if (!item.product?.images?.length) {
    return null;
  }

  const primaryImage =
    item.product.images.find(
      (image) => image.is_primary
    ) ?? item.product.images[0];

  return `${API_URL}/storage/${primaryImage.image_path}`;
}

function getOrderStatusClasses(status: string) {
  switch (status) {
    case "pending":
      return "bg-yellow-100 text-yellow-800";

    case "confirmed":
      return "bg-blue-100 text-blue-800";

    case "processing":
      return "bg-purple-100 text-purple-800";

    case "out_for_delivery":
      return "bg-orange-100 text-orange-800";

    case "delivered":
      return "bg-green-100 text-green-800";

    case "cancelled":
      return "bg-red-100 text-red-700";

    default:
      return "bg-gray-100 text-gray-700";
  }
}

function getPaymentStatusClasses(status: string) {
  switch (status) {
    case "paid":
      return "bg-green-100 text-green-800";

    case "pending":
      return "bg-yellow-100 text-yellow-800";

    case "failed":
      return "bg-red-100 text-red-700";

    case "refunded":
      return "bg-purple-100 text-purple-800";

    default:
      return "bg-gray-100 text-gray-700";
  }
}

export default function AdminOrderDetailPage() {
  const router = useRouter();
  const params = useParams();

  const orderId = String(params.id);

  const [order, setOrder] = useState<Order | null>(null);

  const [orderStatus, setOrderStatus] = useState("");
  const [paymentStatus, setPaymentStatus] = useState("");

  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);

  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");

  /*
  |--------------------------------------------------------------------------
  | Load Order
  |--------------------------------------------------------------------------
  */

  useEffect(() => {
    async function loadOrder() {
      const token = localStorage.getItem(
        "josh-slumber-blis-admin-token"
      );

      if (!token) {
        router.replace("/admin/login");
        return;
      }

      try {
        setLoading(true);
        setError("");

        const response = await fetch(
          `${API_URL}/api/admin/orders/${orderId}`,
          {
            headers: {
              Accept: "application/json",
              Authorization: `Bearer ${token}`,
            },
            cache: "no-store",
          }
        );

        if (response.status === 401) {
          localStorage.removeItem(
            "josh-slumber-blis-admin-token"
          );

          localStorage.removeItem(
            "josh-slumber-blis-admin-user"
          );

          router.replace("/admin/login");
          return;
        }

        const data = await response.json();

        if (!response.ok) {
          throw new Error(
            data.message || "Failed to load order."
          );
        }

        const loadedOrder: Order = data.data;

        setOrder(loadedOrder);
        setOrderStatus(loadedOrder.order_status);
        setPaymentStatus(loadedOrder.payment_status);
      } catch (error) {
        setError(
          error instanceof Error
            ? error.message
            : "Something went wrong while loading the order."
        );
      } finally {
        setLoading(false);
      }
    }

    if (orderId) {
      loadOrder();
    }
  }, [orderId, router]);

  /*
  |--------------------------------------------------------------------------
  | Order Calculations
  |--------------------------------------------------------------------------
  */

  const totalQuantity = useMemo(() => {
    if (!order) {
      return 0;
    }

    return order.items.reduce(
      (total, item) => total + item.quantity,
      0
    );
  }, [order]);

  /*
  |--------------------------------------------------------------------------
  | Save Status
  |--------------------------------------------------------------------------
  */

  async function handleSave() {
    if (!order) {
      return;
    }

    const token = localStorage.getItem(
      "josh-slumber-blis-admin-token"
    );

    if (!token) {
      router.replace("/admin/login");
      return;
    }

    try {
      setSaving(true);
      setError("");
      setSuccess("");

      const response = await fetch(
        `${API_URL}/api/admin/orders/${order.id}`,
        {
          method: "PUT",

          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
            Authorization: `Bearer ${token}`,
          },

          body: JSON.stringify({
            order_status: orderStatus,
          }),
        }
      );

      if (response.status === 401) {
        localStorage.removeItem(
          "josh-slumber-blis-admin-token"
        );

        localStorage.removeItem(
          "josh-slumber-blis-admin-user"
        );

        router.replace("/admin/login");
        return;
      }

      const data = await response.json();

      if (!response.ok) {
        const validationErrors = data.errors
          ? Object.values(data.errors)
              .flat()
              .join(" ")
          : null;

        throw new Error(
          validationErrors ||
            data.message ||
            "Failed to update order."
        );
      }

      const updated: Order = data.data;

      setOrder(updated);
      setOrderStatus(updated.order_status);
      setPaymentStatus(updated.payment_status);

      setSuccess("Order updated successfully.");
    } catch (error) {
      setError(
        error instanceof Error
          ? error.message
          : "Something went wrong while updating the order."
      );
    } finally {
      setSaving(false);
    }
  }

  async function handleCollectPayment() {
    if (
      !order ||
      order.payment_method !== "cash_on_delivery" ||
      order.payment_status !== "pending" ||
      order.order_status === "cancelled"
    ) {
      return;
    }

    if (
      !window.confirm(
        `Confirm that UGX ${Number(order.total).toLocaleString("en-UG")} has actually been received in cash for order ${order.order_number}?`
      )
    ) {
      return;
    }

    const token = localStorage.getItem(
      "josh-slumber-blis-admin-token"
    );

    if (!token) {
      router.replace("/admin/login");
      return;
    }

    try {
      setSaving(true);
      setError("");
      setSuccess("");

      const response = await fetch(
        `${API_URL}/api/admin/orders/${order.id}/collect-payment`,
        {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
            Authorization: `Bearer ${token}`,
          },
          body: JSON.stringify({
            confirm_collected: true,
          }),
        }
      );

      if (response.status === 401) {
        localStorage.removeItem("josh-slumber-blis-admin-token");
        localStorage.removeItem("josh-slumber-blis-admin-user");
        router.replace("/admin/login");
        return;
      }

      const data = await response.json();

      if (!response.ok) {
        const validationErrors = data.errors
          ? Object.values(data.errors).flat().join(" ")
          : null;

        throw new Error(
          validationErrors ||
            data.message ||
            "Unable to confirm cash payment."
        );
      }

      const refreshed = await fetch(
        `${API_URL}/api/admin/orders/${order.id}`,
        {
          headers: {
            Accept: "application/json",
            Authorization: `Bearer ${token}`,
          },
          cache: "no-store",
        }
      );

      if (!refreshed.ok) {
        throw new Error(
          "Payment recorded, but the order could not be refreshed. Reload the page before taking further action."
        );
      }

      const refreshedData = await refreshed.json();
      const updated: Order = refreshedData.data;

      setOrder(updated);
      setOrderStatus(updated.order_status);
      setPaymentStatus(updated.payment_status);
      setSuccess("Cash payment recorded successfully.");
    } catch (error) {
      setError(
        error instanceof Error
          ? error.message
          : "Unable to confirm cash payment."
      );
    } finally {
      setSaving(false);
    }
  }

  /*
  |--------------------------------------------------------------------------
  | Loading
  |--------------------------------------------------------------------------
  */

  if (loading) {
    return (
      <main className="min-h-screen bg-background text-brand-navy">
        <div className="mx-auto max-w-7xl px-6 py-16">
          <div className="rounded-2xl border border-slate-200 bg-white shadow-sm p-10">
            <p className="font-semibold">
              Loading order...
            </p>
          </div>
        </div>
      </main>
    );
  }

  /*
  |--------------------------------------------------------------------------
  | Missing Order
  |--------------------------------------------------------------------------
  */

  if (!order) {
    return (
      <main className="min-h-screen bg-background text-brand-navy">
        <div className="mx-auto max-w-3xl px-6 py-20 text-center">
          <div className="rounded-2xl border border-slate-200 bg-white shadow-sm p-10">
            <h1 className="text-3xl font-bold">
              Order not found
            </h1>

            <Link
              href="/admin/orders"
              className="mt-6 inline-block rounded-full bg-black px-6 py-3 font-semibold text-white"
            >
              Back to Orders
            </Link>
          </div>
        </div>
      </main>
    );
  }

  /*
  |--------------------------------------------------------------------------
  | Timeline Data
  |--------------------------------------------------------------------------
  */

  const timeline = [
    {
      label: "Order Placed",
      description: "Customer submitted the order.",
      date: order.created_at,
      complete: true,
    },
    {
      label: "Confirmed",
      description: "Order accepted and confirmed.",
      date: order.confirmed_at,
      complete: Boolean(order.confirmed_at),
    },
    {
      label: "Paid",
      description: "Payment received successfully.",
      date: order.paid_at,
      complete: Boolean(order.paid_at),
    },
    {
      label: "Out for Delivery",
      description: "Order dispatched for delivery.",
      date: order.out_for_delivery_at,
      complete: Boolean(order.out_for_delivery_at),
    },
    {
      label: "Delivered",
      description: "Order delivered to the customer.",
      date: order.delivered_at,
      complete: Boolean(order.delivered_at),
    },
  ];

  const renderTimeline = () => (
    <div className="space-y-0">
                  {timeline.map((step, index) => {
                  const isLast =
                    index === timeline.length - 1;

                  return (
                    <div
                      key={step.label}
                      className="relative flex gap-5"
                    >
                      {/* Timeline marker */}
                      <div className="flex flex-col items-center">
                        <div
                          className={[
                            "relative z-10 flex h-10 w-10 shrink-0 items-center justify-center rounded-full border-2 text-sm font-bold",
                            step.complete
                              ? "border-brand-navy bg-brand-navy text-white"
                              : "border-slate-200 bg-white text-slate-300",
                          ].join(" ")}
                        >
                          {step.complete ? "✓" : index + 1}
                        </div>

                        {!isLast && (
                          <div
                            className={[
                              "min-h-16 w-0.5 flex-1",
                              step.complete
                                ? "bg-brand-navy"
                                : "bg-black/10",
                            ].join(" ")}
                          />
                        )}
                      </div>

                      {/* Timeline content */}
                      <div
                        className={[
                          "min-w-0 flex-1",
                          !isLast ? "pb-8" : "",
                        ].join(" ")}
                      >
                        <div className="flex flex-wrap items-start justify-between gap-3">
                          <div>
                            <p
                              className={[
                                "font-bold",
                                step.complete
                                  ? "text-black"
                                  : "text-gray-400",
                              ].join(" ")}
                            >
                              {step.label}
                            </p>

                            <p className="mt-1 text-sm text-gray-500">
                              {step.description}
                            </p>
                          </div>

                          <div className="text-right">
                            {step.date ? (
                              <p className="text-sm font-semibold text-gray-700">
                                {formatDate(step.date)}
                              </p>
                            ) : (
                              <span className="rounded-full bg-gray-100 px-3 py-1 text-xs font-semibold text-gray-400">
                                Not yet
                              </span>
                            )}
                          </div>
                        </div>
                      </div>
                    </div>
                  );
                  })}
                </div>
  );

  /*
  |--------------------------------------------------------------------------
  | UI
  |--------------------------------------------------------------------------
  */

  return (
    <main className="min-h-screen bg-background text-brand-navy">
      <div className="mx-auto max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
        <Link
          href="/admin/orders"
          className="inline-flex items-center gap-2 text-sm font-semibold text-slate-500 transition hover:text-brand-navy"
        >
          <span>←</span>
          <span>Back to Orders</span>
        </Link>

        {/* Header */}
        <div className="mt-8 flex flex-wrap items-end justify-between gap-5">
          <div>
            <p className="text-sm font-semibold uppercase tracking-[0.25em] text-gray-500">
              Order
            </p>

            <h1 className="mt-2 text-3xl font-bold sm:text-4xl">
              {order.order_number}
            </h1>

            <p className="mt-2 text-sm text-gray-500">
              Placed {formatDate(order.created_at)}
            </p>
          </div>

          <div className="flex flex-wrap gap-2">
            <span
              className={[
                "rounded-full px-4 py-2 text-sm font-semibold",
                getOrderStatusClasses(order.order_status),
              ].join(" ")}
            >
              {formatText(order.order_status)}
            </span>

            <span
              className={[
                "rounded-full px-4 py-2 text-sm font-semibold",
                getPaymentStatusClasses(order.payment_status),
              ].join(" ")}
            >
              Payment: {formatText(order.payment_status)}
            </span>
          </div>
        </div>

        {/* Messages */}
        {success && (
          <div className="mt-8 rounded-2xl border border-green-200 bg-green-50 p-4 text-sm font-semibold text-green-700">
            {success}
          </div>
        )}

        {error && (
          <div className="mt-8 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm font-semibold text-red-700">
            {error}
          </div>
        )}

        <div className="mt-6 flex flex-col gap-5 lg:mt-8 lg:grid lg:grid-cols-[minmax(0,1fr)_380px] lg:gap-8">
          {/* LEFT */}
          <div className="order-2 min-w-0 space-y-5 lg:order-1 lg:space-y-6">

            {/* Timeline */}
            <section className="rounded-2xl border border-slate-200 bg-white shadow-sm p-6 sm:p-8">
              <div>
                <p className="text-xs font-semibold uppercase tracking-[0.2em] text-gray-400">
                  Progress
                </p>

                <h2 className="mt-2 text-2xl font-bold">
                  Order Timeline
                </h2>

                <p className="mt-2 text-sm text-gray-500">
                  Track this order from placement to delivery.
                </p>
              </div>

              {/* Cancelled Warning */}
              {order.cancelled_at && (
                <div className="mt-6 rounded-2xl border border-red-200 bg-red-50 p-4">
                  <p className="font-bold text-red-700">
                    Order Cancelled
                  </p>

                  <p className="mt-1 text-sm text-red-600">
                    Cancelled {formatDate(order.cancelled_at)}
                  </p>
                </div>
              )}

              {/* Compact mobile progress */}
              <div className="mt-5 lg:hidden">
                <div className="flex items-center justify-between gap-3">
                  <p className="text-sm font-semibold text-brand-navy">
                    {formatText(order.order_status)}
                  </p>
                  <p className="text-xs text-slate-500">
                    {timeline.filter((step) => step.complete).length} of {timeline.length} milestones
                  </p>
                </div>

                <div className="mt-3 flex gap-1.5">
                  {timeline.map((step) => (
                    <div
                      key={step.label}
                      className={`h-2 flex-1 rounded-full ${
                        step.complete ? "bg-brand-navy" : "bg-slate-200"
                      }`}
                    />
                  ))}
                </div>
              </div>

              <details className="group mt-4 lg:hidden">
                <summary className="cursor-pointer list-none rounded-xl border border-slate-200 px-4 py-3 text-sm font-semibold text-brand-navy marker:hidden lg:hidden">
                  <span className="flex items-center justify-between">
                    <span>View Full Timeline</span>
                    <span className="group-open:hidden">+</span>
                    <span className="hidden group-open:inline">−</span>
                  </span>
                </summary>

                <div className="mt-5">
                  {renderTimeline()}
                </div>
              </details>

              {/* Desktop timeline */}
              <div className="mt-8 hidden lg:block">
                {renderTimeline()}
              </div>
            </section>

            {/* Items */}
            <section className="rounded-2xl border border-slate-200 bg-white shadow-sm p-6">
              <div className="flex flex-wrap items-end justify-between gap-4">
                <div>
                  <h2 className="text-2xl font-bold">
                    Order Items
                  </h2>

                  <p className="mt-1 text-sm text-gray-500">
                    {totalQuantity}{" "}
                    {totalQuantity === 1 ? "item" : "items"}
                  </p>
                </div>

                <p className="font-bold">
                  {formatPrice(order.subtotal)}
                </p>
              </div>

              <div className="mt-6 divide-y divide-black/10">
                {order.items.map((item) => {
                  const imageUrl = getProductImage(item);

                  return (
                    <div
                      key={item.id}
                      className="flex gap-5 py-5 first:pt-0 last:pb-0"
                    >
                      <div className="h-24 w-24 shrink-0 overflow-hidden rounded-2xl bg-[#ece8e1]">
                        {imageUrl ? (
                          <img
                            src={imageUrl}
                            alt={item.product_name}
                            className="h-full w-full object-cover"
                          />
                        ) : (
                          <div className="flex h-full w-full items-center justify-center text-3xl">
                            🛏️
                          </div>
                        )}
                      </div>

                      <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap justify-between gap-4">
                          <div>
                            {item.product ? (
                              <Link
                                href={`/products/${item.product.slug}`}
                                target="_blank"
                                className="font-bold hover:underline"
                              >
                                {item.product_name}
                              </Link>
                            ) : (
                              <p className="font-bold">
                                {item.product_name}
                              </p>
                            )}

                            <p className="mt-1 text-sm text-gray-500">
                              {item.variant_name}
                            </p>

                            <p className="mt-2 text-sm text-gray-500">
                              {formatPrice(item.unit_price)} ×{" "}
                              {item.quantity}
                            </p>
                          </div>

                          <p className="font-bold">
                            {formatPrice(item.subtotal)}
                          </p>
                        </div>
                      </div>
                    </div>
                  );
                })}
              </div>
            </section>

            {/* Customer and Delivery */}
            <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-6">
              <details className="group lg:hidden">
                <summary className="cursor-pointer list-none marker:hidden">
                  <div className="flex items-center justify-between gap-3">
                    <h2 className="text-lg font-bold text-brand-navy">
                      Customer & Delivery
                    </h2>
                    <span className="text-xl font-semibold text-brand-navy group-open:hidden">
                      +
                    </span>
                    <span className="hidden text-xl font-semibold text-brand-navy group-open:inline">
                      −
                    </span>
                  </div>

                  <p className="mt-2 text-sm font-medium text-slate-700">
                    {order.customer_name}
                  </p>
                  <p className="mt-1 text-sm text-slate-500">
                    {order.district} · {order.delivery_address}
                  </p>
                  <p className="mt-2 text-xs font-semibold text-brand-navy group-open:hidden">
                    View contact and delivery details
                  </p>
                </summary>

                <div className="mt-5 grid gap-4 border-t border-slate-100 pt-5 sm:grid-cols-2">
                  <Info label="Name" value={order.customer_name} />
                  <Info label="Phone" value={order.phone} />
                  <Info label="Email" value={order.email ?? "Not provided"} />
                  <Info label="District / City" value={order.district} />
                  <Info label="Delivery Address" value={order.delivery_address} />
                  <Info
                    label="Delivery Notes"
                    value={order.delivery_notes ?? "No delivery notes"}
                  />
                </div>
              </details>

              <div className="hidden lg:block">
                <h2 className="text-2xl font-bold text-brand-navy">
                  Customer & Delivery
                </h2>

                <div className="mt-6 grid gap-5 sm:grid-cols-2">
                  <Info label="Name" value={order.customer_name} />
                  <Info label="Phone" value={order.phone} />
                  <Info label="Email" value={order.email ?? "Not provided"} />
                  <Info label="District / City" value={order.district} />
                  <Info label="Delivery Address" value={order.delivery_address} />
                  <Info
                    label="Delivery Notes"
                    value={order.delivery_notes ?? "No delivery notes"}
                  />
                </div>
              </div>
            </section>
          </div>

          {/* RIGHT */}
          <aside className="order-1 min-w-0 space-y-5 lg:order-2 lg:space-y-6">
            {/* Manage */}
            <section className="rounded-2xl border border-slate-200 bg-white shadow-sm p-6">
              <h2 className="text-2xl font-bold">
                Manage Order
              </h2>

              <p className="mt-2 text-sm leading-6 text-gray-500">
                Manage fulfilment and confirm payments securely.
              </p>

              <div className="mt-6">
                <label className="text-sm font-semibold">
                  Order Status
                </label>

                <select
                  value={orderStatus}
                  disabled={saving}
                  onChange={(event) => {
                    setOrderStatus(event.target.value);
                    setSuccess("");
                  }}
                  className="mt-2 w-full rounded-2xl border border-black/10 bg-white px-4 py-3 outline-none focus:border-brand-navy"
                >
                  {ORDER_STATUSES.filter((status) => {
                    const nextStatus: Record<string, string> = {
                      pending: "confirmed",
                      confirmed: "processing",
                      processing: "out_for_delivery",
                      out_for_delivery: "delivered",
                    };

                    return (
                      status.value === order.order_status ||
                      (
                        status.value === nextStatus[order.order_status] &&
                        (
                          order.payment_method === "cash_on_delivery" ||
                          order.payment_status === "paid"
                        )
                      ) ||
                      (
                        status.value === "cancelled" &&
                        order.payment_status !== "paid" &&
                        !["delivered", "cancelled"].includes(order.order_status)
                      )
                    );
                  }).map((status) => (
                    <option
                      key={status.value}
                      value={status.value}
                    >
                      {status.label}
                    </option>
                  ))}
                </select>
              </div>

              <div className="mt-5">
                  <p className="text-sm font-semibold text-brand-navy">
                    Payment Status
                  </p>

                  <div className="mt-2 rounded-xl border border-brand-navy/10 bg-slate-50 px-4 py-3">
                    <span
                      className={`inline-flex rounded-full px-3 py-1 text-xs font-semibold ${getPaymentStatusClasses(order.payment_status)}`}
                    >
                      {formatText(order.payment_status)}
                    </span>


                  </div>
                </div>

              {order.payment_method !== "cash_on_delivery" &&
                order.payment_status !== "paid" &&
                !["cancelled", "delivered"].includes(order.order_status) && (
                  <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3">
                    <p className="text-xs font-semibold leading-5 text-amber-800">
                      Online payment has not been confirmed.
                      Do not fulfil this order until payment
                      is verified.
                    </p>
                  </div>
                )}

              <button
                type="button"
                onClick={handleSave}
                disabled={saving || orderStatus === order.order_status}
                className="mt-6 w-full rounded-xl bg-brand-navy px-6 py-4 font-semibold text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {saving ? "Saving..." : "Save Status"}
              </button>

              {order.payment_method === "cash_on_delivery" &&
                order.payment_status === "pending" &&
                order.order_status !== "cancelled" && (
                  <button
                    type="button"
                    onClick={handleCollectPayment}
                    disabled={saving}
                    className="mt-3 w-full rounded-xl border border-brand-navy bg-white px-4 py-3 text-sm font-bold text-brand-navy transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    {saving ? "Processing..." : "Confirm Cash Received"}
                  </button>
                )}

              <div className="mt-7 border-t border-black/10 pt-6">
                <p className="text-xs font-semibold uppercase tracking-[0.2em] text-gray-400">
                  Payment Method
                </p>

                <p className="mt-2 font-bold">
                  {formatPaymentMethod(order.payment_method)}
                </p>

                {order.paid_at && (
                  <p className="mt-1 text-sm text-gray-500">
                    Paid {formatDate(order.paid_at)}
                  </p>
                )}
              </div>
            </section>

            {/* Totals */}
            <section className="rounded-2xl bg-brand-navy p-6 text-white shadow-sm">
              <h2 className="text-xl font-bold">
                Order Total
              </h2>

              <div className="mt-6 space-y-4">
                <div className="flex justify-between text-sm">
                  <span className="text-white/60">
                    Subtotal
                  </span>

                  <span>
                    {formatPrice(order.subtotal)}
                  </span>
                </div>

                <div className="flex justify-between text-sm">
                  <span className="text-white/60">
                    Delivery
                  </span>

                  <span>
                    {Number(order.delivery_fee) === 0
                      ? "Free"
                      : formatPrice(order.delivery_fee)}
                  </span>
                </div>

                <div className="border-t border-white/15 pt-5">
                  <div className="flex items-end justify-between gap-4">
                    <span className="text-white/60">
                      Total
                    </span>

                    <span className="text-2xl font-bold">
                      {formatPrice(order.total)}
                    </span>
                  </div>
                </div>
              </div>
            </section>
          </aside>
        </div>
      </div>
    </main>
  );
}

function Info({
  label,
  value,
}: {
  label: string;
  value: string;
}) {
  return (
    <div>
      <p className="text-xs font-semibold uppercase tracking-[0.18em] text-gray-400">
        {label}
      </p>

      <p className="mt-1 font-semibold">
        {value}
      </p>
    </div>
  );
}
"use client";

import { BACKEND_BASE_URL } from "@/lib/api";
import { FormEvent, useState } from "react";
import { useRouter } from "next/navigation";
import Link from "next/link";
import Image from "next/image";
import {
  Mail,
  LockKeyhole,
  Eye,
  EyeOff,
  ArrowLeft,
  LoaderCircle,
  AlertCircle,
} from "lucide-react";

export default function AdminLoginPage() {
  const router = useRouter();

  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);

  const [isSubmitting, setIsSubmitting] = useState(false);
  const [error, setError] = useState("");

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();

    setError("");
    setIsSubmitting(true);

    try {
      const response = await fetch(
        `${BACKEND_BASE_URL}/api/admin/login`,
        {
          method: "POST",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
          },
          body: JSON.stringify({
            email,
            password,
          }),
        }
      );

      const data = await response.json();

      if (!response.ok) {
        throw new Error(
          data.message || "Unable to log in."
        );
      }

      localStorage.setItem(
        "josh-slumber-blis-admin-token",
        data.token
      );

      localStorage.setItem(
        "josh-slumber-blis-admin-user",
        JSON.stringify(data.user)
      );

      router.push("/admin");
    } catch (error) {
      setError(
        error instanceof Error
          ? error.message
          : "Something went wrong while logging in."
      );
    } finally {
      setIsSubmitting(false);
    }
  }

  return (
    <main className="relative isolate flex min-h-dvh items-center justify-center overflow-hidden bg-background px-4 py-8 text-text-main sm:px-6 sm:py-12">

      {/* Soft mattress background */}
      <div
        aria-hidden="true"
        className="pointer-events-none absolute -inset-4 -z-10 bg-cover bg-center opacity-45 blur-[3px]"
        style={{
          backgroundImage: "url('/admin-login-background.jpg')",
        }}
      />

      {/* Subtle quilt-inspired background pattern */}
      <div
        aria-hidden="true"
        className="pointer-events-none absolute inset-0 -z-10"
        style={{
          backgroundImage: `
            repeating-linear-gradient(
              45deg,
              transparent,
              transparent 39px,
              color-mix(in srgb, var(--brand-navy) 1%, transparent) 39px,
              color-mix(in srgb, var(--brand-navy) 1%, transparent) 40px
            ),
            repeating-linear-gradient(
              -45deg,
              transparent,
              transparent 39px,
              color-mix(in srgb, var(--brand-navy) 1%, transparent) 39px,
              color-mix(in srgb, var(--brand-navy) 1%, transparent) 40px
            )
          `,
        }}
      />

      {/* Soft brand-colour accents */}
      <div
        aria-hidden="true"
        className="pointer-events-none absolute -left-40 -top-40 -z-10 h-[450px] w-[450px] rounded-full bg-brand-navy/[0.05] blur-[100px]"
      />

      <div
        aria-hidden="true"
        className="pointer-events-none absolute -bottom-40 -right-40 -z-10 h-[450px] w-[450px] rounded-full bg-brand-yellow/20 blur-[100px]"
      />

      <div className="w-full max-w-[440px]">

        <section className="relative overflow-hidden rounded-3xl border border-border-soft bg-surface px-6 py-7 shadow-[0_12px_50px_rgba(4,13,82,0.07)] sm:px-9 sm:py-9">

          <div className="text-center">

            <div className="relative mx-auto h-[76px] w-[200px] sm:h-[86px] sm:w-[220px]">
              <Image
                src="/josh balam logo.png"
                alt="Josh Slumber Bliss"
                fill
                priority
                sizes="220px"
                className="object-contain scale-[3]"
              />
            </div>

            <h1 className="mt-2 text-2xl font-bold tracking-tight text-brand-navy sm:text-[28px]">
              Admin Login
            </h1>

            <p className="mt-2 text-sm leading-6 text-text-muted">
              Sign in to manage your store.
            </p>

            <div className="mx-auto mt-4 h-1 w-10 rounded-full bg-brand-yellow" />

          </div>

          <form
            onSubmit={handleSubmit}
            className="mt-7 space-y-5"
          >

            <div>
              <label
                htmlFor="email"
                className="text-sm font-semibold text-brand-navy"
              >
                Email Address
              </label>

              <div className="relative mt-2">

                <Mail
                  aria-hidden="true"
                  className="pointer-events-none absolute left-4 top-1/2 h-[18px] w-[18px] -translate-y-1/2 text-text-muted"
                />

                <input
                  id="email"
                  type="email"
                  required
                  autoComplete="email"
                  value={email}
                  onChange={(event) =>
                    setEmail(event.target.value)
                  }
                  placeholder="Enter your email address"
                  className="h-[50px] w-full rounded-xl border border-border-soft bg-white pl-11 pr-4 text-base transition placeholder:text-sm placeholder:text-text-muted/70 focus:border-brand-navy focus:ring-2 focus:ring-brand-navy/10"
                />

              </div>
            </div>

            <div>
              <label
                htmlFor="password"
                className="text-sm font-semibold text-brand-navy"
              >
                Password
              </label>

              <div className="relative mt-2">

                <LockKeyhole
                  aria-hidden="true"
                  className="pointer-events-none absolute left-4 top-1/2 h-[18px] w-[18px] -translate-y-1/2 text-text-muted"
                />

                <input
                  id="password"
                  type={showPassword ? "text" : "password"}
                  required
                  autoComplete="current-password"
                  value={password}
                  onChange={(event) =>
                    setPassword(event.target.value)
                  }
                  placeholder="Enter your password"
                  className="h-[50px] w-full rounded-xl border border-border-soft bg-white pl-11 pr-12 text-base transition placeholder:text-sm placeholder:text-text-muted/70 focus:border-brand-navy focus:ring-2 focus:ring-brand-navy/10"
                />

                <button
                  type="button"
                  onClick={() =>
                    setShowPassword((previous) => !previous)
                  }
                  aria-label={
                    showPassword
                      ? "Hide password"
                      : "Show password"
                  }
                  className="absolute right-1 top-1/2 flex h-10 w-10 -translate-y-1/2 items-center justify-center rounded-lg text-text-muted transition hover:bg-surface-soft hover:text-brand-navy"
                >
                  {showPassword ? (
                    <EyeOff className="h-[18px] w-[18px]" />
                  ) : (
                    <Eye className="h-[18px] w-[18px]" />
                  )}
                </button>

              </div>
            </div>

            {error && (
              <div
                role="alert"
                className="flex items-start gap-2.5 rounded-xl border border-red-200 bg-red-50 p-3.5 text-sm font-medium text-red-700"
              >
                <AlertCircle className="mt-0.5 h-4 w-4 shrink-0" />
                <span>{error}</span>
              </div>
            )}

            <button
              type="submit"
              disabled={isSubmitting}
              className="flex h-[52px] w-full items-center justify-center gap-2 rounded-xl bg-brand-navy px-6 font-semibold text-white transition-colors hover:bg-brand-yellow hover:text-brand-navy focus-visible:ring-2 focus-visible:ring-brand-navy focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
            >
              {isSubmitting && (
                <LoaderCircle className="h-4 w-4 animate-spin" />
              )}

              {isSubmitting
                ? "Signing In..."
                : "Sign In"}
            </button>

          </form>

          <div className="mt-6 border-t border-border-soft pt-5 text-center">
            <Link
              href="/"
              className="inline-flex items-center gap-2 text-sm font-medium text-text-muted transition hover:text-brand-navy"
            >
              <ArrowLeft className="h-4 w-4" />
              Back to Store
            </Link>
          </div>

        </section>

        <p className="mt-5 text-center text-xs text-text-muted">
          Josh Slumber Bliss · Management Workspace
        </p>

      </div>
    </main>
  );
}

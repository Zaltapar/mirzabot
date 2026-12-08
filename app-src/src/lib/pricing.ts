/**
 * Client-side mirrors of the server's price helpers (function.php,
 * api/miniapp.php). Keep the step order and per-step rounding identical to
 * mini_extra_price: unit price x amount, global sale, discount code, account
 * discount - each percentage rounded once.
 */

/** Same rounding as the server's applyDiscountPercent. */
export function discountedPrice(gross: number, discount: number): number {
  const base = Number.isFinite(gross) ? gross : 0
  // Guard against an old cached payload that predates the sale field.
  const percent = Number.isFinite(discount) ? Math.max(0, Math.min(discount, 100)) : 0
  if (percent <= 0) return Math.round(base)
  return Math.max(0, Math.round(base - (base * percent) / 100))
}

/**
 * Mirrors mini_extra_price. The UI cannot send a discount code, so that step
 * is always zero here; pass it if the sheet ever gains a code field.
 */
export function extraPrice(
  unitPrice: number,
  amount: number,
  sale: number,
  accountDiscount: number,
  codeDiscount = 0,
): number {
  let price = unitPrice * amount
  if (sale > 0) price = discountedPrice(price, sale)
  if (codeDiscount > 0) price = discountedPrice(price, codeDiscount)
  if (accountDiscount > 0) price = discountedPrice(price, accountDiscount)
  return Math.max(0, Math.round(price))
}

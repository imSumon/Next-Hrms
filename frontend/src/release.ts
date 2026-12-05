/**
 * UX-02B1 / BRAND-BLADE: product branding for the React application. The
 * release version itself comes from the root VERSION file (shared with Laravel);
 * change it only there, and only to a release the Product Owner has approved.
 *
 * Branding assets are byte-identical copies of the official files in /logo,
 * served from frontend/public/branding (root-relative URLs, so they work in
 * development, the UAT preview and future production builds).
 */
export const PRODUCT_NAME = 'NREE HRMS';
export const CORPORATE_NAME = 'Pro-edge';
export const PRODUCT_BY = 'A product by';
export const PRODUCT_TAGLINE = `${PRODUCT_BY} ${CORPORATE_NAME}`;

/** Read from the root VERSION file at build time (BRAND-BLADE); never hard-coded here. */
export const RELEASE_VERSION: string | null = __NREE_RELEASE_VERSION__ || null;

/** Approved maturity: Development/UAT, not production-ready. */
export const RELEASE_MATURITY = 'Development/UAT';

export const BRAND_ASSETS = {
  productLogo: '/branding/nree-logo.png',
  corporateLogo: '/branding/proedge-logo.png',
  favicon: '/branding/nree-favicon.png',
} as const;

export function releaseLabel(): string {
  return RELEASE_VERSION === null ? 'Version not assigned' : `v${RELEASE_VERSION} · ${RELEASE_MATURITY}`;
}

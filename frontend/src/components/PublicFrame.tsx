import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { BRAND_ASSETS, CORPORATE_NAME, PRODUCT_NAME, PRODUCT_TAGLINE, releaseLabel } from '../release';

/**
 * M1-COMMON-ACCESS (D-LOCAL-02): public product frame for NREE HRMS.
 * "Sign in" is a full page load of the real Laravel sign-in (/login), never a
 * client-side route, so authentication always goes through the server.
 */
export const SIGN_IN_URL = '/login';

export function PublicFrame({ children }: { children: ReactNode }) {
  return (
    <div className="flex min-h-screen flex-col bg-[#EEF3F9] text-[#172b4d]">
      <header className="sticky top-0 z-10 border-b border-[#e1e8f1] bg-white/95 backdrop-blur">
        <div className="mx-auto flex w-full max-w-6xl items-center gap-4 px-4 py-3">
          <Link className="flex shrink-0 items-center" to="/" aria-label={`${PRODUCT_NAME} home`}>
            <img src={BRAND_ASSETS.productLogo} alt={PRODUCT_NAME} className="h-10 w-auto" />
          </Link>
          <nav className="ml-auto flex items-center gap-2 text-sm" aria-label="Public">
            <a className="hidden rounded-md px-3 py-2 font-medium text-[#285E96] hover:bg-[#E0EDF9] sm:inline-block" href="/#modules">
              Modules
            </a>
            <a
              className="rounded-md bg-[#2879D1] px-4 py-2 font-semibold text-white shadow-sm hover:bg-[#285E96]"
              href={SIGN_IN_URL}
            >
              Sign in
            </a>
          </nav>
        </div>
      </header>
      <div className="flex-1">{children}</div>
      <footer className="border-t border-[#e1e8f1] bg-white">
        <div className="mx-auto flex w-full max-w-6xl flex-col gap-4 px-4 py-6 text-sm text-[#4a5d78] sm:flex-row sm:items-center sm:justify-between">
          <div className="flex items-center gap-3">
            <img src={BRAND_ASSETS.corporateLogo} alt={CORPORATE_NAME} className="h-8 w-auto" />
            <span>
              <span className="font-semibold text-[#173E6D]">{PRODUCT_NAME}</span> · {PRODUCT_TAGLINE}
            </span>
          </div>
          <span className="text-xs text-[#6b7c93]">{releaseLabel()}</span>
        </div>
      </footer>
    </div>
  );
}

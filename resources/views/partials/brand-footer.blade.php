{{-- BRAND-BLADE: release line and the official Pro-edge corporate logo (light surfaces only). --}}
<footer class="brand-footer">
    <span>{{ config('release.product') }} · {{ config('release.version') ? 'v'.config('release.version') : 'Version not assigned' }} · {{ config('release.maturity') }} · {{ config('release.product_by') }}</span>
    <img src="{{ config('release.assets.corporate_logo') }}" alt="{{ config('release.corporate') }}" class="brand-corporate-logo">
</footer>

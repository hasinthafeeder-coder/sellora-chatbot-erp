{{-- Public legal links: no auth / tenant context required. --}}
@php
    $showSignIn = $showSignIn ?? false;
@endphp
<p class="text-center text-helper">
    <a href="{{ route('privacy-policy') }}" class="font-medium text-primary-700 hover:underline">
        Privacy Policy
    </a>
    <span aria-hidden="true"> · </span>
    <a href="{{ route('terms-of-service') }}" class="font-medium text-primary-700 hover:underline">
        Terms of Service
    </a>
    @if ($showSignIn)
        <span aria-hidden="true"> · </span>
        <a href="{{ route('sign-in') }}" class="font-medium text-primary-700 hover:underline">
            Sign in to {{ \App\Support\Brand::productName() }}
        </a>
    @endif
</p>

<?php

namespace App\Domain\Chatbot\Enums;

/**
 * Distinct from PlatformConnectionStatus and from messaging operational health.
 *
 * Authorization completed ≠ assets validated ≠ webhook ready ≠ messaging available.
 */
enum ConnectionVerificationStatus: string
{
    case Unverified = 'unverified';
    case AssetsValidated = 'assets_validated';
    case PermissionsIncomplete = 'permissions_incomplete';
    case ReauthorizationRequired = 'reauthorization_required';
    case VerificationFailed = 'verification_failed';

    public function label(): string
    {
        return match ($this) {
            self::Unverified => 'Not verified',
            self::AssetsValidated => 'Assets validated',
            self::PermissionsIncomplete => 'Permissions incomplete',
            self::ReauthorizationRequired => 'Reauthorization required',
            self::VerificationFailed => 'Verification failed',
        };
    }
}

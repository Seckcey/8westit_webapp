<?php
/** Product capabilities, not an assertion that a particular phone supports an action. */
declare(strict_types=1);

function mp_mobile_plan(string $platform, string $ownership): array
{
    if (!in_array($platform, ['android','ios','macos'], true) || !in_array($ownership, ['personal','company'], true)) {
        throw new InvalidArgumentException('Choose a supported platform and ownership.');
    }
    $personal = $ownership === 'personal';
    if ($platform === 'android') {
        // Android enrolls into the customer's Intune tenant through managed Google Play, like Apple devices.
        $method = $personal ? 'android_work_profile' : 'android_fully_managed';
        $steps = $personal
            ? ['Your administrator must connect Intune to managed Google Play and allow personally owned work-profile enrollment for your account.',
                'On this Android phone, install Microsoft Intune Company Portal from Google Play and sign in with your work account.',
                'Follow the prompts to set up the work profile. Review the management notice before accepting, then return here after Intune reports the phone.']
            : ['Have your administrator confirm this is a company-owned device and prepare its Intune enrollment profile.',
                'Company enrollment starts during new-device setup, usually by scanning the enrollment QR code from your administrator. Contact support before resetting a device already in use.',
                'Complete the organization setup steps on the device, then return here after Intune reports it.'];
        $privacy = $personal
            ? 'Management applies to the work profile. Personal apps and personal data stay separate.'
            : 'The organization manages company-owned devices, including work apps and device-wide restrictions. Review your organization policy before enrolling.';
        $offboard = $personal
            ? 'Removing the work profile removes work apps and work data. Ask support before removing anything you need to keep.'
            : 'Company-device offboarding can erase the phone. Support must confirm the exact device and obtain explicit approval first.';
    } elseif ($platform === 'ios') {
        $method = $personal ? 'apple_account_driven_user' : 'apple_automated_device';
        $steps = $personal
            ? ['Your administrator must prepare Intune, Apple push notifications, your Managed Apple Account, and account-driven User Enrollment.',
                'On your iPhone or iPad, open Settings, General, VPN & Device Management, then sign in to your work or school account.',
                'Use the account supplied by your business. Review and approve management on the phone, then return here after Intune reports it.']
            : ['Ask your administrator to assign this company-owned device to the correct Intune tenant through Apple Business.',
                'Automated Device Enrollment runs during Setup Assistant on a new or erased device. Contact support before erasing a phone already in use.',
                'Complete the organization enrollment steps on the device, then return here after Intune reports it.'];
        $privacy = $personal
            ? 'Apple User Enrollment separates work data from personal data. Personal photos, messages, and unmanaged app inventory are not available to this portal.'
            : 'Supervised company devices allow broader restrictions and device management. Review your organization policy before enrolling.';
        $offboard = $personal
            ? 'Retiring User Enrollment removes managed work data. Personal data remains on the phone; support must confirm the enrollment type first.'
            : 'Company-device retirement and full erase are different actions. A full erase requires explicit approval for the exact device.';
    } elseif ($personal) {
        $method = 'macos_company_portal';
        $steps = ['Your administrator must prepare Intune and Apple push notifications for your business.',
            'Install Microsoft Intune Company Portal for Mac from Microsoft and sign in with your business account.',
            'Follow the macOS profile approval prompts. Intune management and the Milepost Mac support agent have separate status.'];
        $privacy = 'Mac device enrollment permits broader device management than iPhone User Enrollment. Review the management profile and business policy before approving.';
        $offboard = 'Contact support to remove the management profile and work data safely. Removing Intune does not automatically uninstall the Milepost agent.';
    } else {
        $method = 'macos_automated_device';
        $steps = ['Your administrator must prepare Apple Business or Apple School Manager, the Intune enrollment token, Apple push notifications, and a Mac enrollment profile.',
            'Support must confirm this company Mac is assigned to the correct Intune tenant and choose the approved setup or existing-device enrollment steps. Do not erase it or remove management yourself.',
            'Follow the approved organization enrollment steps. Company Portal may be required for your chosen authentication method; Milepost Mac-agent status remains separate.'];
        $privacy = 'Company Mac enrollment allows organization-wide device policies. Review the assigned management profile and business policy with support before enrollment.';
        $offboard = 'Contact support before retiring management or erasing a company Mac. An erase needs separate approval for this exact device; removing Intune does not uninstall the Milepost agent.';
    }
    return ['platform'=>$platform, 'ownership'=>$ownership, 'method'=>$method, 'steps'=>$steps,
        'privacy'=>$privacy, 'offboarding'=>$offboard, 'requires_device_consent'=>true,
        'may_require_erase'=>$ownership === 'company',
        'automatic_enrollment'=>false, 'portal_commands'=>[],
        'support'=>'Westy can explain reported status and guide safe steps. Your support team must ask for approval before locking, restarting, retiring, erasing, or changing management on a device.'];
}

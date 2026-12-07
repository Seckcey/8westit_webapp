<?php
declare(strict_types=1);

function bd_customer_install_render_reason(array $context, int $clientId): void
{
    $reason = $context['eligibility']['reason'];
    echo e(bd_deploy_reason_text($reason));
    if ($clientId <= 0 || !($context['may_review_client'] ?? false)) return;
    if ($reason === 'customer_company_not_linked') {
        echo ' <a href="' . e(mp_bd_workspace_url('computers', $clientId) . '#client-connection') . '">Review client connection</a>';
    } elseif ($reason === 'no_package_available') {
        echo ' <a href="' . e(mp_bd_workspace_url('products', $clientId)) . '">Review client packages</a>';
    }
}

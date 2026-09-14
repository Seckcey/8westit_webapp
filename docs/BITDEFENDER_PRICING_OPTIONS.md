# Bitdefender pricing — approved standard, billing not activated

Updated September 13, 2026 Pacific time. Frankie approved **$15 per device per month** as the
standard Secure Plus selling price, for the intended **AV/EPP, EDR and MDR Foundations** bundle.
That decision does not authorize invoices, customer charges, license purchases or provider changes.
The supplier allowance remains provisional and configurable; it is separate from the approved rate.

## What the supplier evidence supports

The revised Rain Networks quote 55792, dated August 28, lists GravityZone Cloud MSP Security —
Secure Plus (SKU `2765SEPSN012AAZZ`) at $5.53 for one unit. Its separate 3% portal-payment fee
adds $0.17 to that single-unit quote, total $5.70. The original PDF was retrieved and visually
reviewed; it stays outside Git because it contains private contact details. The quote expires
September 27. A fresh Outlook search of Rain's August 28, 23:57 UTC email explicitly describes
the corrected Secure Plus option as monthly. That supports monthly intent despite the PDF's
generic “One-Time Fees” heading; neither source proves the latest invoice or current bundle
assignment. No email was sent, quote accepted, or payment made by this task.

[Rain's current product page](https://rainnetworks.com/bitdefender) describes Secure Plus as
Secure endpoint protection/EDR plus MDR Foundations, including the vendor's 24/7 monitoring and
response service. [Bitdefender's MSP solution brief](https://www.bitdefender.com/content/dam/bitdefender/business/products/msp-security-solutions/Bitdefender-Security-Solution-for-MSP-SolutionBrief.pdf)
also describes that bundle. A selected bundle must not receive additional charges for its included
AV, EDR, and MDR components. Separately licensed optional products need separate verified costs.

The separately authorized RPM-STEPH deployment on September 14 UTC verified RPM's actual
`mspSecurePlus` assignment, active AV/EDR and **Active — MDR Foundations for MSP** service status.
That provider evidence resolves the RPM bundle assignment; it does not verify Rain's recurring
invoice, supplier fee treatment or a tested SOC response. See the
[RPM acceptance](deployment/RPM_STEPH_BITDEFENDER_2026_09_14.md). No customer invoice or charge was issued.

## Cost-based retail options

The standard $15 rate is approved; other rows remain comparison options, not approved discounts
or separate product prices. Use a provisional **$5.70 per device
per month** supplier allowance for comparison. Rain's actual fee is not necessarily a fixed $0.17
per device: confirm payment method, fee basis, quantity rounding and invoice treatment.

| Retail per device/month | Contribution after provisional supplier cost | Margin before other delivery costs | Suggested use |
| --- | --- | --- | --- |
| $12 | $6.30 | 52.5% | Negotiated volume or an existing managed-service bundle |
| **$15** | **$9.30** | **62.0%** | **Approved standard Secure Plus price** |
| $18 | $12.30 | 68.3% | Standalone managed service when its additional support/reporting scope is defined |

Margin is `(retail - supplier cost) / retail`; contribution is not net profit. These figures
exclude 8 West labor, RMM/infrastructure expense, customer payment fees, taxes, credits and other
service delivery costs. At 100 devices, $15 produces $1,500 monthly revenue and $930 after the
provisional $570 supplier allowance. With another $2/device of monthly delivery cost, contribution
would fall to $730 and margin to 48.7%. If desired margin is 60%, supplier cost alone implies a
$14.25 floor; total delivery cost must be used before treating that as a sustainable floor.

Use **$15/device/month** as the standard. Any negotiated discount needs its own agreement approval.
Define onboarding, policy review, health monitoring,
customer communication and incident-response responsibilities explicitly. Bitdefender's MDR
service must not be sold as unlimited 8 West breach recovery, guaranteed prevention, or automatic
proof that every endpoint is enrolled. Do not promise optional patching, encryption or XDR unless
that product and operational service are actually licensed and supported.

## Before automated billing

Reconcile a current Rain invoice with the enrolled companies and provider usage. Establish the
accepted SKU, unit basis, monthly cutoff, removals, minimums, fee treatment and bundle mapping.
Current provider usage shows separate endpoint, EDR and MDR quantities; do not assume each is a
separate purchased line, and never charge the aggregate endpoint control total as another SKU.

Record the approved standard and each accepted service scope on its Coastmark agreement. Store
supplier unit cost, fee treatment and effective dates as configurable commercial inputs when billing
is implemented; never hard-code the provisional $5.70 into Milepost or derive charges from package
module switches. Included AV/EPP, EDR and MDR Foundations must not be billed again as add-ons.
Invoice from immutable client/product/period usage with adjustment/reversal
handling. Managed-computer counts, a requested installation and the company mapping itself are
not licensed-product consumption. Unknown or stale evidence blocks automatic charging.

The selling-price decision is approved; invoice execution remains unauthorized. Client-specific
installation is implemented in the [next slice](BITDEFENDER_CUSTOMER_DEPLOYMENT.md), with production
activation tracked separately. Bulk deployment and the security usage billing adapter remain deferred.

# Base Network Monitor

I built this WordPress dashboard to follow Base network activity and the issued supply of native USDC. It is part of my public learning and development work on Base.

**[Live dashboard](https://guenterwiestner.com/base-network-monitor/)** · Maintainer: [Günter Wiestner / gingi1](https://github.com/gingi1)

## What it shows

- Daily transactions, active sender addresses and median transaction fees from growthepie.
- A 30-day transaction chart with an expandable daily-value table and weekly comparison.
- Native USDC total supply measured on Base at a finalized block.
- USDC comparisons against the exact daily measurement 7, 30 and 90 days before the latest sample.
- An interactive USDC SVG line chart with period buttons, pointer readout and keyboard/touch range selector.
- Dark responsive styling, signed green/red changes and an expandable USDC table.

Missing comparison measurements are shown as unavailable. Historical values are not estimated; gaps in the USDC chart are not connected. USDC supply is the issued token amount, not trading volume, TVL or a count of users.

## Installation

Requires WordPress 6.2+ and PHP 7.4+ according to the plugin header. No build step, API key, wallet connection or paid plugin is required.

1. Create a folder named guenterwiestner-base-monitor inside wp-content/plugins.
2. Copy guenterwiestner-base-monitor.php into that folder.
3. Activate GuenterWiestner Base Network Monitor in WordPress.
4. Add this shortcode to a page using a Shortcode block or Elementor Shortcode widget:

```
[guenterwiestner_base_monitor]
My introduction to the dashboard.
[/guenterwiestner_base_monitor]
```

The first dataset becomes available after a successful scheduled fetch. Existing measurements from the live site are stored in its WordPress database and are not included in this repository. A fresh installation starts its own USDC history.

## Data sources and attribution

Network metrics: [growthepie](https://www.growthepie.com/chains/base), via https://api.growthepie.com/v1/fundamentals.json. Attribution retained under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). Selection and weekly comparison by GuenterWiestner.com.

USDC: [Circle's native USDC contract on Base](https://basescan.org/token/0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913), queried through https://mainnet.base.org using eth_call, totalSupply() and the finalized block tag. Amounts use six token decimals. Dates are UTC.

Third-party data and services remain subject to their own terms. No separate software license has been assigned to this repository yet; the data attribution above is not a license for the plugin code.

## Updates and failure handling

WordPress schedules a daily gw_base_monitor_refresh event. Missing schedules are recreated during init. Network series retain up to 90 entries; USDC retains up to 180 successful daily samples, at most one per UTC date.

HTTP, malformed-response and RPC-result failures preserve stored snapshots. Failure timestamps are stored in gw_base_error_network or gw_base_error_usdc, with a deduplicated retry scheduled after one hour. WordPress-Cron requires site requests unless the host runs an external cron. A retry time is therefore not a guaranteed wall-clock execution time.

The USDC panel warns when its latest sample is more than two UTC calendar days old. Network metrics mark a last-available state when older than three days. These are freshness indicators, not a live API-status monitor. Full-page caching may delay visible updates.

## Verification record — 14 December 2026

| Check | Result |
| --- | --- |
| WordPress plugin editor save | Successful; live page loaded afterwards |
| USDC 7/30/90 chart controls | Switched successfully |
| Keyboard sample selection | Home selected the first visible sample |
| USDC table | 11 existing daily measurements retained |
| Network table | 30 daily rows opened successfully |
| Mobile USDC panel at 390px viewport | clientWidth 333px; scrollWidth 333px |
| Negative change color | Verified red for USDC and network weekly comparison |
| Missing 30/90-day comparisons | Unavailable state shown |

Not yet verified by a controlled test: actual upstream outage, the hourly retry execution, the next daily cron execution, positive-change rendering with a live positive dataset, and a clean installation on another WordPress site. These checks are not claimed as passed. This is an independent project, not a professional audit.

## Version history

- 1.1.0: Daily network dashboard and native USDC sampling.
- 1.2.0: Redesigned USDC panel, interactive line chart, exact-date comparisons, 180-sample retention and schedule repair.
- 1.2.1: Failure timestamps and hourly retries; signed color styling also applied to the network weekly comparison.

The published PHP file is the deployed source snapshot, including its embedded original-version backup and verification comments. Before changing an installation, back up both the plugin and its WordPress database.

## Related work

- [Base Builder DApp and smart contracts](https://github.com/gingi1/My-Base-Smart-Contracts)
- [Digital tool-loan receipt on Base Sepolia](https://github.com/gingi1/tool-loan-base)

This dashboard reads public data and does not send user transactions. Builder Code integration and grant eligibility are not claimed. No grant application has been submitted through this repository.

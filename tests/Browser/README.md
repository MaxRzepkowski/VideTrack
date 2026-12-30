# Browser checks

Run from the repository root on a Linux Docker host with Bash and OpenSSL.
Use the normal development dependencies in `vendor` and `node_modules`,
the development image (`DEV_IMAGE`, default `videtrack-dev`) and a local
Playwright image with Node 24 and its browsers. Point `PLAYWRIGHT_CORE`
at an installed **matching** driver directory. The runner uses that driver's
bundled PNG codec. The combination below uses Playwright 1.62.0.

```sh
git archive HEAD | docker build -f docker/prod/Dockerfile -t videtrack:journeys -
export PLAYWRIGHT_CORE="$PWD/node_modules/playwright-core"
scripts/e2e.sh videtrack:journeys mcr.microsoft.com/playwright:v1.62.0-noble chromium
```

Build from the same revision as the checkout. The first UI comes from the
production image and the update is compiled from the working tree. The runner
does not install tools, pull images or publish ports. A missing engine fails
the run. Use `firefox` or `webkit` as the last argument to switch browsers.

Each invocation migrates a fresh SQLite volume, seeds accounts and reads
the saved rows through a separate read-only connection. The app and browser
share an isolated loopback interface. Provider responses come from local
fixtures. A request to an unknown provider endpoint fails the run.
The shell removes the run's containers and volumes on exit.

By default all four suites run. Set `E2E_SUITE` to run a single suite.

- `library` checks history, keyboard editing, timezone detection and list membership across navigation.
- `recovery` changes the language, interrupts translation downloads and closes a pending device connection.
- `visual` checks layout, regions and contrast on 16 Polish pages at three widths.
- `pwa` switches builds with two tabs open, saves the draft and disconnects the app to test offline navigation.

## Review a run

The first line gives the report directory under `storage/snapshots`.
Check `results.json` for layout measurements and axe results. Review incomplete
checks individually. The report keeps the initial target and reason, the
result after scrolling it into view and the computed colors for unresolved
contrast checks. Gradients and overlapping elements can require inspection.

Without a reference, the visual suite captures candidates and skips pixel
comparison. Keep reviewed PNGs in a separate directory per engine under a
reference root. Use the same image, fonts and browser version for both runs.
The six files use widths 320, 390 and 1280 with suffixes `-0.png` for the
dashboard and `-6.png` for notification settings.

```sh
E2E_SUITE=visual E2E_REFERENCE="$PWD/storage/snapshots/reviewed" \
    scripts/e2e.sh videtrack:journeys mcr.microsoft.com/playwright:v1.62.0-noble chromium
```

This reads `reviewed/chromium/` as a read-only mount. Missing files and any
pixel differences fail the comparison. The report includes the actual PNG,
an `expected-` copy and a `diff-` image with changed pixels in red. Review
and promote new references manually.

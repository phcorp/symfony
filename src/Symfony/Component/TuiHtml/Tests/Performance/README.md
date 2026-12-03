Compare the original TuiHtml proposal with the current working tree from the repository root:

```console
python3 src/Symfony/Component/TuiHtml/Tests/Performance/compare-renderers.py \
    --baseline 0a58181346c337a9d4299080f233f35d2fcc41af \
    --execute --output /tmp/renderer-benchmark.json
```

Install the TuiHtml development dependencies first. The benchmark requires 64-bit PHP with `getrusage()`, Python 3.9 or later, Git and tar. The command uses `php` from `PATH`; `--php` selects another executable and `--autoload` selects another dependency autoloader. The baseline must be an available Git commit containing the original `Symfony\Bridge\TuiHtml` implementation. No checkout, index or Git reference is changed. Omit `--execute` to prepare source snapshots without running PHP. `--samples 1` runs a diagnostic pair; the default is nine pairs.

Run while other tests, browsers and benchmarks are idle. The driver exports the baseline from Git, copies current production sources into a separate temporary directory, and freezes its own harness. Each sample uses an independent PHP process with PCOV and CLI OPcache disabled. The selected source tree supplies every Tui, TuiHtml and HtmlRenderer class; source hashes are checked before and after each process. The external Composer autoloader supplies other dependencies.

The four workloads are unchanged frames, text mutation, class mutation and scrolling at 24, 200 and 1,000 paragraphs. Both engines receive identical literal HTML and a 100 × 40 terminal with 8 × 16 document-unit cells. Each process records construction, a cold frame and twelve subsequent frames. Results retain mutation and end-to-end costs, first-dirty costs, CPU and wall time, and per-process managed peak memory. Warm medians use frames five through twelve. Execution order alternates between pairs.

The driver reconstructs complete physical frames outside the timed region. A calibration checks that the comparison distinguishes visible glyphs, foregrounds, backgrounds and attributes. Only foreground on an undecorated blank cell is ignored. Every pair must match text and normalized visible styles across all thirteen frames before timing results are reported as comparable. Raw styled hashes, terminal output sizes, focus and scroll witnesses, source receipts and physical frames remain available in the temporary run directory. Hyperlink targets and focused editing controls require their separate functional tests.

The report retains each process's values and paired timing ratios. A source or frame mismatch stops the comparison and preserves an incomplete report. Matching output does not establish performance acceptance; investigate material regressions and report diagnostic pairs separately from the final nine-pair results.

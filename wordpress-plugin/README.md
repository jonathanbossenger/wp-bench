# WP-Bench for WordPress Studio

Benchmark the AI models connected to your WordPress site, from wp-admin. No
Python, Docker, or API key files.

Scores are for your own comparisons. They are **not comparable with official
WP-Bench scores**, which come from the Docker grader.

## Use it

1. Build the packages from the repository root. This step needs the Python
   harness (`pip install -e ./python`); people you give the files to do not.

   ```bash
   python wordpress-plugin/build.py
   ```

2. Create a site with the plugin and the Anthropic, Google, and OpenAI provider
   plugins:

   ```bash
   studio create --path ~/Studio/wp-bench --name "WP-Bench" \
     --blueprint "$PWD/dist/wp-bench-studio.zip"
   ```

   Or install `dist/wp-bench.zip` on an existing site running WordPress 7.0 or
   later. Any provider plugin for the WordPress AI client works.

3. Add your API key under **Settings → Connectors**.
4. Open **Tools → WP-Bench**. On the **Models** tab, search for and tick the
   models to compare. Your selection is remembered.
5. On the **Benchmark** tab, choose a number of tests and run.

Each test is one paid request per model, so start with 10 or 25 tests. Keep the
tab open and visible during a run. If it is interrupted, open the run again and
select **Resume**: finished tests and paid answers are kept.

**Run self-check** grades the known-good answers without calling any model. Use
it to confirm that the sandbox works in your browser.

### Requirements

- A secure page: `http://localhost:…` or HTTPS. An `http://example.local` domain
  does not work, because browsers block the sandbox there.
- Access to `playground.wordpress.net`, which serves the sandbox.

## How it works

The site asks the model for an answer through the WordPress AI client. The
browser then runs that answer in a new [WordPress Playground](https://wordpress.org/playground/)
with WordPress 7.1, PHP 8.2, SQLite, and no network, using the same verifier as
the Docker grader. The site scores the result and the sandbox is discarded.

Model-written code never runs in your site. The sandbox is a WebAssembly runtime
in a cross-origin frame, and receives only the code and its checks, never your
content or API keys.

## Differences from the command line

- Covers `wp-core-v1` only. `wp-cli-v1` needs Bash.
- Uses each provider plugin's default output limit. An answer cut off by that
  limit is graded as it is, and flagged in the test details.
- Reports tokens but not cost.
- 10, 25, and 50 tests are the same tests as `wp-bench run --limit N`.

Exported results use the harness's JSON structure, so
`notebooks/results_report.ipynb` can read them from `output/`.

## Development

`build.py` writes `data/`, so this directory can be symlinked into a site's
`wp-content/plugins/wp-bench` after a build. Rerun it after changing `runtime/`
or the dataset.

Prompts, artifact parsing, and scoring mirror the Python harness;
`pytest python/tests/test_studio_plugin_parity.py` compares the two. List a test
in `unsupported-tests.json` with a reason if Playground cannot run it.

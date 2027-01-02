Every pull request to this repository runs the checks in [`ci.yml`](https://github.com/UAMS-Web/uams-statamic/blob/main/.github/workflows/ci.yml). This page covers the one test workflow a person starts by hand: **Package host tests**.

A pull request that changes PHP code under `app` also runs [`mutation.yml`](https://github.com/UAMS-Web/uams-statamic/blob/main/.github/workflows/mutation.yml). It changes that code in small ways and reports each change that no test notices. It can take more than an hour, and a merge does not wait for it.

## What the workflow runs

The site installs a set of `uams-web/*` packages. Some of their tests need the whole site around them, so they cannot run in the package's own checks. Each package keeps those tests in its `tests/Feature` folder.

[`package-host-tests.yml`](https://github.com/UAMS-Web/uams-statamic/blob/main/.github/workflows/package-host-tests.yml) runs them here. It installs the site, replaces the installed copy of the package with the version you name, checks that the two match file for file, and runs the tests. The package's own autoloading and Laravel discovery settings come from the version you name. The packages it depends on do not: they stay the versions the site has installed. Use it before merging a package change that could affect the site.

It covers only `uams-web/*` packages that the site installs.

## Start a run

**Read the changes first.** A run executes the package's code in this repository's workflow. A commit on a pull request can come from a fork, so it can be code nobody here has read. Start a run only for a version whose changes you have read, and enter a pull request's commit, not its branch, so nothing can be added after you read it.

1. Open [Package host tests](https://github.com/UAMS-Web/uams-statamic/actions/workflows/package-host-tests.yml) in the Actions tab and select **Run workflow**. You need write access to this repository.
2. Leave the branch as `main`. It sets which version of the site the tests run in.
3. Enter the package's Composer name, such as `uams-web/aether-people`. The default is the WordPress importer, `uams-web/aether-wordpress-importer`.
4. Enter the branch, tag or commit of the package to test. For a pull request, use the full SHA of its last commit, so the result stays tied to that commit.

The same from a terminal:

```bash
gh workflow run package-host-tests.yml --repo UAMS-Web/uams-statamic \
  -f package=uams-web/aether-wordpress-importer -f ref=<commit SHA>
```

## How the files are split

The test files are divided among up to eight jobs, called shards, that run at the same time. Each file runs in exactly one shard. A package with fewer than eight files gets one shard per file.

The split aims for shards of similar length, using the run times recorded in [`.github/package-host-test-timings.json`](https://github.com/UAMS-Web/uams-statamic/blob/main/.github/package-host-test-timings.json). A file with no recorded time is treated as an average one, so a new file always runs. When one shard takes much longer than the others, update the recorded times from the table in a run's summary.

## Read and report the result

- **Host tests result** is the job to read. It passes only when every shard passed.
- The run's name shows the package and the version as you typed it. Each shard's name shows the exact commit that was tested.
- The run's summary lists every file with its result and its time in seconds. A failing file does not stop the others. The shard's log holds the test output.
- A skipped test is not a passing test. Some of the importer's tests skip because they need export files that are not stored here. The shard's log gives the number skipped.

Report a result on the package's pull request: link the run, name the commit from the shard names, and give the result with any failing files and the number of tests skipped. After a new commit is pushed to that pull request, the result no longer applies. Start another run.

## When a run fails before the tests

| Message | Cause |
| --- | --- |
| `is not a uams-web/* dependency in composer.lock` | The name is misspelled, or the site does not install that package. |
| `has no host tests at this ref` | That version of the package has no test files in `tests/Feature`. |
| `The vendored package does not match the ref` | The copy of the package is incomplete. The message lists the files. Nothing was tested. |

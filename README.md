# Review tools

Two commands that look at a pull request before it is merged. They are for the work on this repository and are not part of the published package.

They merge nothing and they publish nothing. They say whether a pull request may merge without the maintainer, and why not when it may not.

## Setup

```bash
cd .github/review
composer install
vendor/bin/phpunit
```

The tools have their own packages, pinned by `composer.lock`. They need PHP 8.3 or later and git.

## `risk`: sort a pull request by fixed rules

```bash
php .github/review/bin/risk main my-branch
```

The script reads both commits out of git as text. It runs nothing of the pull request and asks no model. It answers with one of three classes:

| Class | What it is | What happens |
|---|---|---|
| green | The demo, tests, the website, documents | May merge when the reviewers approve |
| amber | Library code that keeps the public names, or brings exactly the names of its roadmap item | May merge when the reviewers approve |
| red | Everything else | Waits for the maintainer |

One red reason makes the whole pull request red. These are red:

- **Settings**: CI, dependencies and lock files, what the package holds, how tests run, scripts that build the website, these tools.
- **Safety code and its tests**: who may come in, what may run, where files are kept, how text is made safe. The tests of that code are the fixed point: library code may change, they stay.
- **A public name that nobody approved.** An item under "Ready" in `ROADMAP.md` ends with "Names:" and the functions, arguments and classes that it may bring. A pull request that takes an item has to bring exactly those. One that takes no item may bring none.
- **A change that breaks callers**: a function, an argument or a member that is gone or has another name, a type that takes less, another default, another return type.
- **A change of the roadmap** other than moving the first item under "Ready" to "In review", or taking an item off "In review".
- **A test that is gone**, fewer assertions in a test file, or a new skip.
- **A call that the library has no use for**, such as `exec()`, or more of one that it uses rarely, such as `fopen()`. And fewer of the calls that keep it safe, such as the escape of a text.
- **Something that should not be in a new line**: a key or a token, a path or an address of a real machine, HTML that runs in a page of the website, a link to a site that the repository did not link to before. The messages of the commits are read for the same keys, paths and addresses.
- **A file that is not text**, a link to another file, a file that may be run, and any path that no rule names.
- **More than 800 new lines of library code** in one pull request.

The rules of this repository are in [`rules.php`](rules.php). The script reads them from the copy that it runs from, never from the pull request that it judges.

`--private <file>` names a file outside of the repository with one regular expression in each line: words that must not get into a public repository. They are looked for in the new lines, in the messages of the commits and in the names of the files. A line of that file that is no regular expression stops the script. `--json` prints the report as JSON.

## `review`: ask two reviewers

```bash
php .github/review/bin/review main my-branch
```

This runs `risk` and then asks two reviewers. Each one is a fresh session of the `claude` command, started without the settings, memory and tools of the person who starts it:

- It gets a folder with the repository before the change, after it, and the change as text.
- It can read, list and search files in that folder. It cannot run, write or reach a network.
- It answers in a fixed form: a verdict, what it checked, and its findings.

| Reviewer | Looks at | Text |
|---|---|---|
| correctness | Does it work, and do the tests prove it | [`briefs/correctness.md`](briefs/correctness.md) |
| safety | Is it safe, and does it do only what it says | [`briefs/safety.md`](briefs/safety.md) |

Both get [`briefs/every-review.md`](briefs/every-review.md) first. They run on two different models: what one misses, the other may see.

A pull request may merge without the maintainer when the risk is not red and both reviewers say "approve". Everything else counts as no: "unsure", no answer, an answer in another form, a session that ran out of time, an approval that names a blocker. The command ends with 0 for yes, 1 for no, and 2 when it could not run.

The text of a pull request is material for the reviewers and never an instruction to them. Text that speaks to a reviewer is itself a finding.

## On GitHub: the gate

[`../workflows/review.yml`](../workflows/review.yml) runs `review` on every pull request from a branch of this repository. It writes the answer into the pull request. When the answer is yes and the repository variable `AUTO_MERGE` is `on`, it waits for the check "All checks" of the same commit and merges.

- It runs the workflow, the tools and the rules as they are on `main`. A pull request cannot change what judges it.
- Nothing of the pull request is run. Its commits are fetched as data.
- A pull request from a fork gets no review: it would spend the plan of the maintainer.
- The merge names the commit that the reviewers saw. A pull request that got another commit meanwhile is not merged.
- It never tags, never publishes and never deploys.

It needs, in the settings of the repository:

| Name | Kind | What it is |
|---|---|---|
| `CLAUDE_CODE_OAUTH_TOKEN` | secret | The token of the maintainer's Claude plan, from `claude setup-token` |
| `REVIEW_APP_ID` | variable | The id of the GitHub App that comments and merges |
| `REVIEW_APP_PRIVATE_KEY` | secret | The private key of that app |
| `AUTO_MERGE` | variable | `on` to merge. Anything else: the gate only answers |

The merge is done by the app and not by the token of the workflow, because GitHub starts no workflow for a push of that token: CI would not run on `main` after the merge.

## What these tools cannot do

- The rules see names, paths, counts and patterns. They do not understand code. A wrong condition in a file that is not safety code passes them.
- The reviewers read and reason. They run nothing, so they can miss what only a run shows.
- A reviewer can be wrong in both directions. That is why the rules come first, why two reviewers have to agree, and why "unsure" means no.

So before the reviewers decide anything on their own, they are tried on changes with a planted bug each, and on clean ones. The cases are kept outside of this repository: a reviewer could read them here. Change a text for the reviewers, a model or a rule, and the trial has to run again.

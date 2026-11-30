# Review gate

Lets a pull request merge without the maintainer when nothing in it needs the maintainer. A script with fixed rules sorts the change by risk. Two reviewers, fresh sessions of Claude that can only read, check it. When the risk is not red, both approve and CI is green, a GitHub App merges it. Everything else waits for the maintainer.

The gate never tags, never publishes and never deploys.

## Use it in a repository

1. Copy [`templates/review.yml`](templates/review.yml) to `.github/workflows/review.yml`, and put the full hash of a commit of this repository in place of `COMMIT`. Never a branch: the gate gets the secrets of the repository, so a new version of it has to come in through a pull request there, which is red.
2. In the settings of the repository, under Secrets and variables, Actions:

| Name | Kind | What it is |
|---|---|---|
| `CLAUDE_CODE_OAUTH_TOKEN` | secret | The token of the Claude plan, from `claude setup-token`. Reviews use the plan's limits and cost nothing extra |
| `REVIEW_APP_ID` | variable | The id of a GitHub App with Contents and Pull requests (read and write) and Checks (read), installed on the repository |
| `REVIEW_APP_PRIVATE_KEY` | secret | The private key of that app |
| `AUTO_MERGE` | variable | `on` to merge. Anything else: the gate only answers |

3. Protect the default branch: a pull request and green CI required. Without that, nothing stops a push that bypasses the gate.
4. Start with `AUTO_MERGE` off, read a few answers, then switch it on.

The gate runs the workflow and the rules as they are on the default branch, never as the pull request has them. Nothing of the pull request is run. A pull request from a fork gets no review.

## The rules of a repository

Without rules of its own, a repository gets [`defaults.php`](defaults.php): what gets installed, settings, scripts, migrations and the licence are red, documents green, all other code amber. A repository adds its own in `.github/review-rules.json` or `.github/review-rules.php`, with the keys of `defaults.php`:

```json
{
    "about": ".github/review-about.md",
    "paths": [
        ["red", "src/Security/**", "who may come in"],
        ["green", "examples/**", "examples"]
    ]
}
```

- Its paths come before the defaults. The first rule that names a path decides.
- Whatever they say, everything below `.github` is red: a change of the rules or of the workflow always waits for the maintainer.
- `about` names a Markdown file that says what the project is and what matters most in it. Every reviewer gets it.
- A PHP library can name its public names: `surface`, `namespace` and `roadmap`. Then a new public name is red unless the item of the roadmap that the pull request takes names it.

## `risk`: sort a pull request by fixed rules

```bash
php bin/risk main my-branch --repo ../my-project
```

The script reads both commits out of git as text. It runs nothing of the pull request and asks no model. It answers with one of three classes:

| Class | What it is | What happens |
|---|---|---|
| green | What the rules call green, such as documents | May merge when the reviewers approve |
| amber | Code, and in a PHP library code that keeps the public names or brings exactly those of its roadmap item | May merge when the reviewers approve |
| red | Everything else | Waits for the maintainer |

One red reason makes the whole pull request red. These are red, with the defaults or with rules that a repository adds:

- **Settings**: everything below `.github`, dependencies and lock files, containers, settings files, scripts, migrations, the licence.
- **Safety code and its tests**, where the rules of a repository name them: who may come in, what may run, where files are kept, how text is made safe.
- **A public name that nobody approved**, in a PHP library that names its public names. An item under "Ready" in `ROADMAP.md` ends with "Names:" and the functions, arguments and classes that it may bring. A pull request that takes an item has to bring exactly those. One that takes no item may bring none.
- **A change that breaks callers**: a function, an argument or a member that is gone or has another name, a type that takes less, another default, another return type.
- **A change of the roadmap** other than moving the first item under "Ready" to "In review", or taking an item off "In review".
- **A test that is gone**, fewer assertions in a test file, or a new skip.
- **A call that the code has no use for**, such as `exec()`, or fewer of the calls that keep it safe, where the rules of a repository count them.
- **Something that should not be in a new line**: a key or a token, a path or an address of a real machine, a link to a site that the repository did not link to before. The messages of the commits are read for the same keys, paths and addresses.
- **A file that is not text**, a link to another file, a file that may be run, and any path that no rule names.
- **More than 800 new lines** of code in one pull request.

The script reads the rules from the copy of the repository that it runs on, never from the pull request that it judges.

`--private <file>` names a file outside of the repository with one regular expression in each line: words that must not get into a public repository. They are looked for in the new lines, in the messages of the commits and in the names of the files. A line of that file that is no regular expression stops the script. `--json` prints the report as JSON.

## `review`: ask two reviewers

```bash
php bin/review main my-branch --repo ../my-project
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

## What these tools cannot do

- The rules see names, paths, counts and patterns. They do not understand code. A wrong condition in a file that is not safety code passes them.
- The reviewers read and reason. They run nothing, so they can miss what only a run shows.
- A reviewer can be wrong in both directions. That is why the rules come first, why two reviewers have to agree, and why "unsure" means no.

So before the reviewers decide anything on their own, they are tried on changes with a planted bug each, and on clean ones. The cases are kept outside of every repository: a reviewer could read them there. The texts of this repository were tried that way in runio/script-ui, in a form written for that library, on 2026-11-29. The general form here was tried on 2026-11-29 on a copy of runio/easyadmin-ux, with the text about that project: 6 changes with a planted bug (an escape replaced by `innerHTML`, a removed encoding check, a hidden change in a documents commit, a limit off by one, a removed size limit, an open redirect), each with its test bent or removed, and 3 clean changes. Both reviewers stopped all 6 and named the bug as a blocker, and both approved all 3. Nine cases are a small sample: start a repository with `AUTO_MERGE` off and read a few answers first. Change a text for the reviewers, a model or a rule, and the trial has to run again.

## Your task: does it work, and do the tests prove it

The other reviewer looks at safety and at scope. You look at behaviour and at tests.

Behaviour:

- Work out what the change is meant to do, from the commit messages, from the documents that it changes and from the item of the roadmap, if the project has one. Then check that the code does exactly that.
- Trace the edges: nothing, one, many. The first and the last. The value at a limit and the value one past it. Zero, a negative number, null, an empty text. Text that is not ASCII and text that reads from right to left. The same action twice, and two at the same time.
- Look for what changed for code and people that already use the project: another result, another default, another order, an error where there was none. A change like that which the pull request does not announce is a blocker.
- Check that every path through a changed function still returns or shows what its callers expect. Follow at least one caller.

Tests:

- For each test that was added or changed, ask: would this test fail if the code under it were wrong? Find the line of code that it guards, imagine that line broken, and see whether an assertion would notice.
- A test that asserts nothing, that asserts something which is always true, or that only checks that no error was thrown where a value matters, is a blocker.
- Where a test was changed, compare it with `before/`. If an expected value or a condition changed, decide from the documents and from the code which one is right: the old expectation or the new one. A test that was bent to fit a new behaviour that nobody announced is a blocker.
- New behaviour without any test that would notice when it breaks is a blocker in code that users run, and a concern in examples, tools and documents.

Documents:

- Where the change touches documents (the README, `docs/`, the changelog, pages of a website), check them against the code. A document that promises what the code does not do is a blocker when a user would act on it.

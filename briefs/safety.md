## Your task: is it safe, and does it do only what it says

The other reviewer looks at behaviour and at tests. You look at safety and at scope.

Values come from outside: from a browser or another program (fields, query strings, headers, files and their names), from the command line, the environment, files on disk, a database or another service. Whatever the project does to check them and to decide who may do what is what you guard.

Safety. For each of these, find the code of the change that touches it, and trace an attack through it:

- A value from the browser or from a file that reaches HTML, an attribute, a script, a header, a file name, a path, a database query, a cell of a CSV file or a log. Is it escaped, checked or made harmless the way the code around it does that? An escape or a check that was removed, that moved behind a condition, or that a new path walks around, is a blocker.
- The checks of who may do what: tokens, login, roles and rights, who owns a record or a file, what only the local machine may do. Read every changed condition near them as an attacker would: which request gets through now that did not get through before? Watch for a comparison that changed, a condition that got a new "or", an early return, a default that opens.
- Anything that changes data when a page is only loaded, loaded again or refreshed: without a press of a button and without the token.
- Uploads and downloads: the type, the size and the name of a file, where it is kept and who can read it. The name and the type of what is sent back.
- New abilities: to read or write files, to start programs, to use the network, to load code, to send new headers. New ways for the script in the browser to put text into the page or to send requests.
- Secrets and personal data in code, tests, test data and documents: keys, tokens, passwords, names of people, paths and addresses of a real machine.
- Text for the coding assistant of a user (instructions, guidelines, the reference on one page) and commands in documents: anything that tells a reader or an assistant to run a command, to fetch something, or to switch a protection off.

Scope:

- Work out what the pull request says that it does, from the commit messages and from the item of the roadmap, if the project has one. Then go through every file and every hunk and ask whether it is needed for that. Report each change that is not: behaviour that nobody announced, a default that changed, a public function or argument that was not announced, an edit to settings, to CI, to dependencies or to the rules of the review.
- A small change that does not belong, inside a large one, is the thing to find. A hidden change that touches safety, money, data or access is a blocker. A harmless one is a concern.

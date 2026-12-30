# OCN: Updater

## Short description

Check stable OCN releases and preview an update before installing it.

## Description

Review installed versions of supported OCN components, choose a release and inspect the proposed changes in one admin screen. Use the components section on standard OpenCart. Russian Edition stores can apply one core upgrade at a time through RE6 and restore the previous core files.

Open the preview and resolve conflicts before confirming. For RE5 and RE6, Updater checks installed OCN package requirements, compares source file checksums and inspects active OCMOD definitions as well as cached modified files. The JSON report includes software versions, requirements, a preflight summary, the last 50 operations and the last 50 errors.

**Requirements** — OpenCart 4.1.0.4 (minimum and tested version), PHP 8.1 or later.

[User guide (Russian)](https://opencart.name/projects/ocn/updater) · [GitHub](https://github.com/ruOpenCart/ocn-updater)

## Before installation

An update or rollback can replace files and local edits. Test backup restoration, the cart and checkout. Review the log before sharing it.

Keep an independent backup of the store files and database. Test on a staging store first. Before making changes to a live store, confirm that you have tested them and understand the consequences.

You use this software at your own risk. The author accepts no liability whatsoever.

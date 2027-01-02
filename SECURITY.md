# Security policy

## Supported versions

Security fixes go into the current release line of Course Control Hub (`1.3.x`) on the Moodle versions declared in
[`version.php`](version.php). Older releases get no separate fixes; please update.

## Reporting a vulnerability

Please do not describe a vulnerability in a public issue, pull request or forum.

1. Open the [Security tab](https://github.com/ralferlebach/moodle-local_coursectrl/security) of this repository and choose **Report a vulnerability**. The
   report is visible to you and the maintainer only.
2. If the button is not offered, open an [issue](https://github.com/ralferlebach/moodle-local_coursectrl/issues) that says no more than that you have found a
   security problem. The maintainer then arranges a private way to send the details.

Helpful details: plugin and Moodle version, the role that is needed, the steps, and what can be read or
changed. Please use a test site and no data of real people.

A confirmed problem is fixed first and published afterwards, with a note in the [changelog](CHANGELOG.md).
Problems of Moodle itself belong to [Moodle's security process](https://moodledev.io/general/development/process/security).

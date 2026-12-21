<?php
// Reference plugin version.php for the `version --reference-plugin-dir` CI check.
// The version is older than tests/Fixture/moodle-local_ci, so the latest policy must pass.

defined('MOODLE_INTERNAL') || die();

/** @var object $plugin */
$plugin->version = 2015070900;

<?php
/**
 * Representative logout: POST + CSRF only. It clears the rep session keys
 * (keeping a concurrent admin session intact) and rotates the session id.
 */

require_once __DIR__ . '/../inc/agent.php';

agent_session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

csrf_check_post();

unset($_SESSION['agent_user'], $_SESSION['agent_login_time'], $_SESSION['agent_otp_id']);
session_regenerate_id(true);

flash('success', $textbotlang['panel']['agentLoggedOut']);
header('Location: ../agent-login.php');
exit;

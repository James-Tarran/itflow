<?php

/*
 * ITFlow - Database update to version 3.9.2 (from 3.9.1)
 * Included by admin/database_updates.php - do not access directly
 *
 * Microsoft 365 mail through Microsoft Graph (functions/mail_graph.php) - what
 * Graph last said about the mailbox connected on Admin > Settings > Mail > OAuth:
 *   settings.config_mail_graph_token - the Graph token, NULL when there is none.
 *   settings.config_mail_graph_token_expires_at - when it runs out, or when an
 *     app that couldn't use Graph is asked again; NULL - not asked yet.
 *   settings.config_mail_graph_scopes - the Graph permissions it carries:
 *     Mail.Send sends through Graph, Mail.ReadWrite reads the mailbox through it.
 *
 * Re-runnable: each column is added only where it isn't there yet.
 */

defined('FROM_DB_UPDATER') || die("Direct file access is not allowed");

    $itflow_column = function ($table, $column) use ($mysqli) {
        $result = mysqli_query($mysqli, "SELECT 1 FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = '$column' LIMIT 1");
        return $result && mysqli_num_rows($result) > 0;
    };

    if (!$itflow_column('settings', 'config_mail_graph_token')) {
        mysqli_query($mysqli, "ALTER TABLE `settings` ADD `config_mail_graph_token` text DEFAULT NULL AFTER `config_mail_oauth_access_token_expires_at`");
    }
    if (!$itflow_column('settings', 'config_mail_graph_token_expires_at')) {
        mysqli_query($mysqli, "ALTER TABLE `settings` ADD `config_mail_graph_token_expires_at` datetime DEFAULT NULL AFTER `config_mail_graph_token`");
    }
    if (!$itflow_column('settings', 'config_mail_graph_scopes')) {
        mysqli_query($mysqli, "ALTER TABLE `settings` ADD `config_mail_graph_scopes` text DEFAULT NULL AFTER `config_mail_graph_token_expires_at`");
    }

    /*
     * Fork (James-Tarran/itflow): installs from before this merge had Microsoft Graph sending of their own - a
     * 'microsoft_graph' Sending provider, and two settings columns to go with it (2.7.9.php). ITFlow's own Graph
     * sending takes over from here, as part of the microsoft_oauth provider, so:
     *   - the provider becomes microsoft_oauth, noted as having Mail.Send - it goes on through Graph, a failure is
     *     said rather than SMTP tried, and 4.6.5 sets The app has to Graph
     *   - the access token kept is forgotten, as it may be Graph's, which SMTP and IMAP can't sign in with. The refresh
     *     token stays, so there is nothing to connect again.
     *   - the two columns go, nothing reads them now
     */
    if ($itflow_column('settings', 'config_mail_oauth_access_token_provider')) {
        mysqli_query($mysqli, "UPDATE `settings` SET config_mail_oauth_access_token = NULL, config_mail_oauth_access_token_expires_at = NULL
            WHERE COALESCE(config_mail_oauth_access_token_provider, '') NOT IN ('google_oauth', 'microsoft_oauth')");
        mysqli_query($mysqli, "ALTER TABLE `settings` DROP COLUMN `config_mail_oauth_access_token_provider`");
    }
    mysqli_query($mysqli, "UPDATE `settings` SET config_smtp_provider = 'microsoft_oauth', config_mail_graph_scopes = 'Mail.Send'
        WHERE config_smtp_provider = 'microsoft_graph'");
    if ($itflow_column('settings', 'config_mail_oauth_consented_resources')) {
        mysqli_query($mysqli, "ALTER TABLE `settings` DROP COLUMN `config_mail_oauth_consented_resources`");
    }

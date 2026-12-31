<?php

/*
 * API - tickets/reply.php
 * Adds a reply/note to a ticket. Mirrors the agent UI's ticket reply flow
 * (agent/post/ticket.php): a Public reply bumps ticket_updated_at, counts as
 * the first response, and can optionally be emailed as a reply in ITFlow is -
 * to the ticket's contact and its CCs.
 *
 * ticket_replies/create.php is ITFlow's own endpoint for this. This one is
 * kept for what already calls it - its parameters, defaults and answer
 * differ: a reply here is Public unless it says otherwise.
 *
 * POST Parameters:
 *   ticket_id (required)
 *   reply (required) - the reply/note text
 *   reply_type (optional) - "Public" (default) or "Internal"
 *   notify (optional) - 1 (default) to also email a Public reply, 0 to skip
 *   client_id (optional) - needed when the key's user is limited to certain clients
 */

require_once '../validate_api_key.php';

require_once '../require_post_method.php';

require_once "../../../includes/load_global_settings.php";

$ticket_id = intval($_POST['ticket_id'] ?? 0);
$reply = isset($_POST['reply']) ? mysqli_real_escape_string($mysqli, $_POST['reply']) : '';
$reply_type = (isset($_POST['reply_type']) && strtolower($_POST['reply_type']) === 'internal') ? 'Internal' : 'Public';
$notify = isset($_POST['notify']) ? intval($_POST['notify']) : 1;

$update_count = false;

if (!empty($ticket_id) && $reply !== '') {

    // Within the key user's clients - and the client named, when one is
    $ticket_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id " . apiClientScopeSql('ticket_client_id') . " LIMIT 1"));
    $ticket_client_id = intval($ticket_row['ticket_client_id'] ?? 0);

    // A closed ticket takes no replies, as on its page
    if ($ticket_row && $ticket_row['ticket_closed_at'] === null && ($client_id == 0 || $ticket_client_id === intval($client_id))) {

        $ticket_prefix = escapeSql($ticket_row['ticket_prefix']);
        $ticket_number = intval($ticket_row['ticket_number']);

        $insert_sql = mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = '$reply', ticket_reply_type = '$reply_type', ticket_reply_time_worked = '00:00:00', ticket_reply_by = 0, ticket_reply_ticket_id = $ticket_id");

        if ($insert_sql) {
            $reply_id = mysqli_insert_id($mysqli);
            $update_count = 1;

            // Pictures in it as data kept as the ticket's files (functions/ticket_pictures.php)
            ticketPicturesSaveReply($reply_id);

            mysqli_query($mysqli, "UPDATE tickets SET ticket_updated_at = NOW() WHERE ticket_id = $ticket_id");

            // First response, and whether it met the SLA (functions/sla.php)
            if ($reply_type == 'Public' && empty($ticket_row['ticket_first_response_at'])) {
                setTicketFirstResponse($ticket_id);
            }

            logAudit("Ticket", "Reply", "$ticket_prefix$ticket_number replied to via API ($api_key_name) and was a $reply_type reply", $ticket_client_id, $ticket_id);
            logAudit("API", "Success", "Replied to ticket $ticket_prefix$ticket_number via API ($api_key_name)", $ticket_client_id);

            // Email it as a reply in ITFlow is - in the ticket's conversation, and kept with the reply (functions/ticket.php)
            if ($reply_type == 'Public' && $notify == 1) {
                ticketMailReply($ticket_id, (string) getFieldById('ticket_replies', $reply_id, 'ticket_reply'), '', false, [], $reply_id);
            } else {
                ticketReplyEmailed($reply_id, false);
            }

            triggerCustomAction($reply_type == 'Internal' ? 'ticket_reply_agent_internal' : 'reply_reply_agent_public', $ticket_id);
        }
    }
}

// Output
require_once '../update_output.php';

<?php

/*
 * API - tickets/update.php
 * Generic partial-update endpoint for a ticket's fields (status, assigned
 * technician, priority, subject, project, etc.) - only fields present in the
 * POST body are changed, everything else keeps its current value. See
 * ticket_model.php (shared with create.php) for the full field list.
 *
 * client_id is only needed when the key's user is limited to certain clients.
 * When it is sent it has to be the ticket's own.
 *
 * ticket_status is any active status but Closed (that is close.php's). Moving
 * into or out of Resolved keeps ticket_resolved_at and the SLA in step.
 * Reassigning the ticket logs an internal note and notifies the newly
 * assigned technician, mirroring the agent UI's reassignment flow.
 * A closed ticket stays as it was.
 */

require_once '../validate_api_key.php';

require_once '../require_post_method.php';

// Parse ID
$ticket_id = intval($_POST['ticket_id'] ?? 0);

// Default
$update_count = false;

if (!empty($ticket_id)) {

    // Within the key user's clients - and the client named, when one is
    $ticket_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT * FROM tickets WHERE ticket_id = $ticket_id AND ticket_closed_at IS NULL " . apiClientScopeSql('ticket_client_id') . " LIMIT 1"));

    if ($ticket_row && ($client_id == 0 || intval($ticket_row['ticket_client_id']) === intval($client_id))) {

        // What it links to is checked against its own client, whether or not one was named
        $client_id = intval($ticket_row['ticket_client_id']);

        // Assign model values from POST, falling back to the current ticket values.
        require_once 'ticket_model.php';

        $ticket_prefix = escapeSql($ticket_row['ticket_prefix']);
        $ticket_number = intval($ticket_row['ticket_number']);

        $previous_status = intval($ticket_row['ticket_status']);
        $previous_assigned_to = intval($ticket_row['ticket_assigned_to']);

        $status = isset($_POST['ticket_status']) ? intval($_POST['ticket_status']) : $previous_status;
        if ($status !== $previous_status && ($status === TICKET_STATUS_CLOSED
            || !mysqli_num_rows(mysqli_query($mysqli, "SELECT 1 FROM ticket_statuses WHERE ticket_status_id = $status AND ticket_status_active = 1")))) {
            header("HTTP/1.1 400 Bad Request");
            $return_arr['success'] = "False";
            $return_arr['message'] = "ticket_status $status isn't an active status a ticket can be moved to here - close one with tickets/close.php.";
            echo json_encode($return_arr);
            exit();
        }
        $resolving = $status === TICKET_STATUS_RESOLVED && $previous_status !== TICKET_STATUS_RESOLVED;
        $reopening = $status !== TICKET_STATUS_RESOLVED && $previous_status === TICKET_STATUS_RESOLVED;
        $resolved_sql = $resolving ? ", ticket_resolved_at = NOW()" : ($reopening ? ", ticket_resolved_at = NULL" : '');

        $update_sql = mysqli_query($mysqli, "UPDATE tickets SET ticket_subject = '$subject', ticket_details = '$details', ticket_priority = '$priority', ticket_status = $status, ticket_billable = $billable, ticket_vendor_ticket_number = '$vendor_ticket_number', ticket_vendor_id = $vendor_id, ticket_assigned_to = $assigned_to, ticket_contact_id = $contact, ticket_asset_id = $asset, ticket_project_id = $ticket_project_id$ticket_project_phase_sql, ticket_updated_at = NOW()$resolved_sql WHERE ticket_id = $ticket_id AND ticket_client_id = $client_id LIMIT 1");

        if ($update_sql) {
            $update_count = mysqli_affected_rows($mysqli);

            // Pictures in its details as data kept as its files, and any taken out deleted (functions/ticket_pictures.php)
            ticketPicturesSaveTicket($ticket_id, ['prune' => true]);

            logTicketHistory($ticket_id, "Edited via the API ($api_key_name)");

            // The people it's about, when sent - exactly these (functions/ticket_link.php)
            if ($people_ids !== null && ticketPeopleReady()) {
                $update_count += linkSet('ticket', $ticket_id, 'contact', $people_ids);
            }

            // A new priority can mean another SLA - as the priority picker on the ticket page
            if (stripslashes($priority) !== (string) $ticket_row['ticket_priority']) {
                applyTicketSla($ticket_id);
            }

            // On or off a project
            if ($ticket_project_id !== intval($ticket_row['ticket_project_id'])) {
                // Its SLA goes, or comes back counted from now, while project tickets are kept apart (functions/project_tickets.php)
                projectTicketMoved($ticket_id, $ticket_row['ticket_project_id']);
                $project = $ticket_project_id ? projectRow($ticket_project_id) : null;
                logTicketHistory($ticket_id, $project ? "Added to project " . escapeSql(projectReference($project) . ' - ' . $project['project_name']) . " via the API ($api_key_name)" : "Taken out of its project via the API ($api_key_name)");
            }

            // A new status - its SLA clock, history and custom action, as ticket_replies/create.php and resolve.php
            if ($status !== $previous_status) {
                if ($resolving && empty($ticket_row['ticket_first_response_at'])) {
                    setTicketFirstResponse($ticket_id);
                }
                syncTicketSlaClock($ticket_id);
                if ($resolving) {
                    setTicketResolutionSlaMet($ticket_id);
                    logTicketHistory($ticket_id, "Resolved via the API ($api_key_name)");
                    triggerCustomAction('ticket_resolve', $ticket_id);
                } else {
                    if ($reopening) {
                        resetTicketResolutionSla($ticket_id);
                    }
                    logTicketHistory($ticket_id, "Status set to " . escapeSql(getTicketStatusName($status)) . " via the API ($api_key_name)");
                    ticketStatusMovedByAgent($ticket_id, $previous_status, $status);
                }
            }

            // Mirror the agent UI's reassignment note + notification, only when it actually changed
            if ($assigned_to !== $previous_assigned_to) {
                $agent_name = 'Unassigned';
                if ($assigned_to) {
                    $tech_row = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT user_name FROM users WHERE user_id = $assigned_to LIMIT 1"));
                    $agent_name = $tech_row ? escapeSql($tech_row['user_name']) : 'Unassigned';
                }

                mysqli_query($mysqli, "INSERT INTO ticket_replies SET ticket_reply = 'Ticket assigned to $agent_name via API ($api_key_name).', ticket_reply_type = 'Internal', ticket_reply_time_worked = '00:00:00', ticket_reply_by = 0, ticket_reply_ticket_id = $ticket_id");

                if ($assigned_to) {
                    mysqli_query($mysqli, "INSERT INTO notifications SET notification_type = 'Ticket', notification = 'Ticket $ticket_prefix$ticket_number was assigned to you', notification_action = '" . escapeSql('/agent/' . ticketUrl($ticket_id, $client_id)) . "', notification_client_id = $client_id, notification_user_id = $assigned_to");
                }
            }

            logAudit("Ticket", "Edit", "$ticket_prefix$ticket_number ticket via API ($api_key_name)", $client_id, $ticket_id);
            logAudit("API", "Success", "Edited ticket $ticket_prefix$ticket_number via API ($api_key_name)", $client_id, $ticket_id);
        }
    }
}

// Output
require_once '../update_output.php';

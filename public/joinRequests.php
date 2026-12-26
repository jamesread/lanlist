<?php

require_once 'includes/common.php';
require_once 'includes/functionality/join_requests.php';

requirePriv('JOIN_REQUESTS');

if (isset($_POST['action'])) {
    lanlistRequireCsrfPost();

    switch ($_POST['action']) {
        case 'approve':
            if (lanlistApproveJoinRequest(fromRequestRequireInt('id')) === null) {
                redirect('account.php', 'Request not found.');
            }

            redirect('joinRequests.php', 'Approve');
            break;
        case 'deny':
            lanlistDenyJoinRequest(fromRequestRequireInt('id'));

            redirect('joinRequests.php', 'Denied');
            break;
    }
}

require_once 'includes/widgets/header.php';

$tpl->assign('requests', lanlistFetchJoinRequests());
$tpl->display('joinRequests.tpl');

require_once 'includes/widgets/footer.php';

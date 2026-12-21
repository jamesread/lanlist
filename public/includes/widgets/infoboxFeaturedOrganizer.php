<?php

$sql = 'SELECT o.title, o.id, o.blurb FROM organizers o WHERE 1=1' . lanlistSqlPublicOrganizerVisible('o') . ' ORDER BY rand() LIMIT 1';
$stmt = $db->prepare($sql);
$stmt->execute();
$org = $stmt->fetchRow();

if ($org === false) {
    return;
}

?>

<div class = "infobox">
        <h2>Featured organizer: <a href = "<?php echo htmlspecialchars(url('organizer', ['id' => (int)$org['id'], 'title' => $org['title']])); ?>"><?php echo htmlspecialchars((string)$org['title'], ENT_QUOTES, 'UTF-8'); ?></a></h2>

<?php
if (lanlistOrganizerHasLogo($org['id'])) {
    $tpl->assign('organizerId', $org['id']);
    $tpl->assign('logoUrl', getOrganizerLogoUrl($org['id']));
    $tpl->assign('skipLogoBox', true);

    $tpl->display('infobox.organizerLogo.tpl');
}
?>
        <p><?php echo htmlspecialchars((string)$org['blurb'], ENT_QUOTES, 'UTF-8'); ?></p>
</div>

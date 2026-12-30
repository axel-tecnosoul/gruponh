<?php
if (!empty($_SESSION['error_comercial'])) { ?>
    <div class="alert alert-danger" role="alert"><?=escaparHtml($_SESSION['error_comercial'])?></div><?php
    unset($_SESSION['error_comercial']);
}

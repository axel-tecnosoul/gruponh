<?php
session_start();
session_unset();

header('Location: login.php?salida=1', true, 303);
exit;

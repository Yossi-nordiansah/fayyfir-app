<?php
session_start();
$qs = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
header("Location: ../daftar-staff" . $qs);
exit();

<?php 

$fd = "check.txt";
fwrite($fd, 'Hello World');
fclose($fd);

?>
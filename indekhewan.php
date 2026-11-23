<?php
require_once 'kucing.php';
require_once 'anjing.php';

$kucing = new Kucing("Mimi", 2);
$anjing = new Anjing("Doggy", 3);

$daftar = [$kucing, $anjing];

echo "<h2>Data Hewan</h2>";
foreach ($daftar as $h) {
    echo "Nama   : " . $h->getNama() . "<br>";
    echo "Umur   : " . $h->getUmur() . " tahun<br>";
    echo "Jenis  : " . $h->getJenis() . "<br>";
    echo "Suara  : " . $h->getSuara() . "<br><br>";
}
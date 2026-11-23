<?php
require_once 'hewan.php';

class Kucing extends Hewan {
    public function getJenis() {
        return "Kucing";
    }

    public function getSuara() {
        return "Meong";
    }
}
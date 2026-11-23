<?php
require_once 'hewan.php';

class Anjing extends Hewan {
    public function getJenis() {
        return "Anjing";
    }

    public function getSuara() {
        return "Hei, Antek-antek asing";
    }
}
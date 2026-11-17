<?php
echo "<table border='1' cellpadding='4'>";

// Baris header
echo "<tr><td>bilangan</td>";
for ($j = 1; $j <= 10; $j++) {
    echo "<td bgcolor='lime'>$j</td>";
}
echo "</tr>";

// Baris isi
for ($i = 1; $i <= 10; $i++) {
    echo "<tr>";
    echo "<td bgcolor='lime'>$i</td>";
    for ($j = 1; $j <= 10; $j++) {
        $warna = (($i + $j) % 2 == 0) ? "yellow" : "cyan";
        echo "<td bgcolor='$warna'>" . ($i * $j) . "</td>";
    }
    echo "</tr>";
}

echo "</table>";
?>
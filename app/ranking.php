<?php
declare(strict_types=1);

// Zachowaj stare odnośniki do rankingu po przeniesieniu ocen do „Moich recenzji”.
header('Location: my_reviews.php?sort=rating_desc', true, 302);
exit;

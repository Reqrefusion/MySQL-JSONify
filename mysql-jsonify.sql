-- MySQL-JSONify sample schema and data
-- ------------------------------------
-- Passwords are stored as bcrypt hashes (password_hash). The plain values for
-- the demo accounts below are pass1 .. pass5. Authority levels: 0 = admin,
-- 1 = regular user (lower number = more privilege).

SET NAMES utf8mb4;
SET time_zone = "+00:00";
START TRANSACTION;

DROP TABLE IF EXISTS `Shop_Products`;
DROP TABLE IF EXISTS `users`;

CREATE TABLE `users` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(120) NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `authority` INT(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `users` (`username`, `password`, `authority`) VALUES
('Nicklas766',     '$2y$10$.7uZCvS61i5Tp2Dz8..px.F3IcwKo4rOTo03s95HUE5nnQSSWORTy', 0),
('Rasmus Lerdorf', '$2y$10$dmJPI9upt0Obovs6XMw5ueOUgve5MRUCm6qgWb7CGI8xxh/024LkC', 0),
('Jessica',        '$2y$10$9fnJZKkVXuj2/eSknkCtK./ismJx.BNpPmVmiEWkBMmxQ6Y0hmdze', 0),
('Steve',          '$2y$10$wo8P2FpvJBIY98qHtEOxd.NCO7mXUGPgYbP.uaj2.L8fbV1ZB6Cq6', 1),
('Adam',           '$2y$10$JfezQkc9eSVQ5r7jDnJ.nOg64W.iDTmbwnY0u0ZGfJ.NB1O/aBhx6', 1);

CREATE TABLE `Shop_Products` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `user_id` INT(11) NOT NULL,
  `product_name` VARCHAR(500) NOT NULL,
  `price` INT(11) NOT NULL,
  `category` VARCHAR(500) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `Shop_Products` (`user_id`, `product_name`, `price`, `category`) VALUES
(1, 'Samsung Galaxy S7 Edge', 600, 'Mobile Phone'),
(3, 'Google Nexus', 450, 'Mobile Phone'),
(2, 'Apple iPhone 6', 630, 'Mobile Phone'),
(1, 'Sony Vaio', 1200, 'Laptop'),
(5, 'Samsung T.V', 900, 'T.V'),
(4, 'Apple iPad', 710, 'Tablet'),
(1, 'MacBook Pro', 1000, 'Laptop'),
(2, 'Dell Laptop', 950, 'Laptop'),
(3, 'Canon EOS 700D DSLR Camera', 550, 'Camera'),
(4, 'Nikon D7100 DSLR Camera', 670, 'Camera');

COMMIT;

-- MySQL-JSONify sample schema and data
-- ------------------------------------
-- Things that stand on their own have a table each (users, roles, products,
-- categories). Where two of them are connected, a relation table holds the
-- connection (user_roles, user_products, product_categories). A price cannot
-- exist without its product, so prices carries product_id itself. Changes are
-- not kept as old rows: every change goes to logs.
--
-- The demo passwords are pass1 .. pass5, stored as bcrypt hashes.

SET NAMES utf8mb4;
SET time_zone = "+00:00";

DROP TABLE IF EXISTS `logs`;
DROP TABLE IF EXISTS `role_permissions`;
DROP TABLE IF EXISTS `user_permissions`;
DROP TABLE IF EXISTS `permissions`;
DROP TABLE IF EXISTS `fields`;
DROP TABLE IF EXISTS `resources`;
DROP TABLE IF EXISTS `prices`;
DROP TABLE IF EXISTS `product_categories`;
DROP TABLE IF EXISTS `user_products`;
DROP TABLE IF EXISTS `user_roles`;
DROP TABLE IF EXISTS `categories`;
DROP TABLE IF EXISTS `products`;
DROP TABLE IF EXISTS `roles`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `Shop_Products`;

CREATE TABLE `users` (
  `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `username` VARCHAR(120) NOT NULL UNIQUE,
  `password` VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `roles` (
  `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(60) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `user_roles` (
  `user_id` INT NOT NULL,
  `role_id` INT NOT NULL,
  PRIMARY KEY (`user_id`, `role_id`),
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `products` (
  `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(200) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `categories` (
  `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(100) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `user_products` (
  `user_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  PRIMARY KEY (`user_id`, `product_id`),
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `product_categories` (
  `product_id` INT NOT NULL,
  `category_id` INT NOT NULL,
  PRIMARY KEY (`product_id`, `category_id`),
  FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `prices` (
  `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `product_id` INT NOT NULL UNIQUE,
  `amount` DECIMAL(12,2) NOT NULL,
  FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Who may do what, built the same way as the rest: sections and their fields
-- (a field cannot exist without its section), rules that belong to a field, and
-- relation tables that give a rule to roles or to single users.
CREATE TABLE `resources` (
  `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(120) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `fields` (
  `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `resource_id` INT NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `label` VARCHAR(250) NOT NULL,
  UNIQUE KEY (`resource_id`, `name`),
  FOREIGN KEY (`resource_id`) REFERENCES `resources` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Values: 'no', 'own', 'all', or NULL = "not decided here". No rule means no.
CREATE TABLE `permissions` (
  `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `field_id` INT NOT NULL,
  `can_select` ENUM('no','own','all') NULL,
  `can_insert` ENUM('no','own','all') NULL,
  `can_update` ENUM('no','own','all') NULL,
  `can_delete` ENUM('no','own','all') NULL,
  FOREIGN KEY (`field_id`) REFERENCES `fields` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `role_permissions` (
  `role_id` INT NOT NULL,
  `permission_id` INT NOT NULL,
  PRIMARY KEY (`role_id`, `permission_id`),
  FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `user_permissions` (
  `user_id` INT NOT NULL,
  `permission_id` INT NOT NULL,
  PRIMARY KEY (`user_id`, `permission_id`),
  FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- No foreign keys: history stays when the user or the row is gone.
CREATE TABLE `logs` (
  `id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `user_id` INT NULL,
  `username` VARCHAR(120) NULL,
  `table_name` VARCHAR(64) NOT NULL,
  `row_key` VARCHAR(191) NOT NULL,
  `action` ENUM('insert','update','delete') NOT NULL,
  `old_values` LONGTEXT NULL,
  `new_values` LONGTEXT NULL,
  KEY (`table_name`, `row_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

START TRANSACTION;

INSERT INTO `users` (`username`, `password`) VALUES
('Nicklas766', '$2y$10$.7uZCvS61i5Tp2Dz8..px.F3IcwKo4rOTo03s95HUE5nnQSSWORTy'),
('Rasmus Lerdorf', '$2y$10$dmJPI9upt0Obovs6XMw5ueOUgve5MRUCm6qgWb7CGI8xxh/024LkC'),
('Jessica', '$2y$10$9fnJZKkVXuj2/eSknkCtK./ismJx.BNpPmVmiEWkBMmxQ6Y0hmdze'),
('Steve', '$2y$10$wo8P2FpvJBIY98qHtEOxd.NCO7mXUGPgYbP.uaj2.L8fbV1ZB6Cq6'),
('Adam', '$2y$10$JfezQkc9eSVQ5r7jDnJ.nOg64W.iDTmbwnY0u0ZGfJ.NB1O/aBhx6');

INSERT INTO `roles` (`id`, `name`) VALUES
(1, 'admin'), (2, 'editor'), (3, 'user'), (4, 'everyone'), (5, 'logged_in');

INSERT INTO `user_roles` (`user_id`, `role_id`) VALUES (1, 1), (2, 1), (3, 2), (4, 3), (5, 3);

INSERT INTO `products` (`name`) VALUES
('Samsung Galaxy S7 Edge'), ('Google Nexus'), ('Apple iPhone 6'), ('Sony Vaio'), ('Samsung T.V'),
('Apple iPad'), ('MacBook Pro'), ('Dell Laptop'), ('Canon EOS 700D DSLR Camera'), ('Nikon D7100 DSLR Camera');

INSERT INTO `categories` (`name`) VALUES ('Mobile Phone'), ('Laptop'), ('T.V'), ('Tablet'), ('Camera'), ('Apple');

INSERT INTO `user_products` (`user_id`, `product_id`) VALUES
(1, 1), (3, 2), (2, 3), (1, 4), (5, 5), (4, 6), (1, 7), (2, 8), (3, 9), (4, 10);

INSERT INTO `product_categories` (`product_id`, `category_id`) VALUES
(1, 1), (2, 1), (3, 1), (3, 6), (4, 2), (5, 3), (6, 4), (6, 6), (7, 2), (7, 6), (8, 2), (9, 5), (10, 5);

INSERT INTO `prices` (`product_id`, `amount`) VALUES
(1, 600), (2, 450), (3, 630), (4, 1200), (5, 900), (6, 710), (7, 1000), (8, 950), (9, 550), (10, 670);

INSERT INTO `resources` (`id`, `name`) VALUES
(1, '*'),
(2, 'products'),
(3, 'categories'),
(4, 'users'),
(5, 'roles'),
(6, 'permissions'),
(7, 'sections'),
(8, 'fields'),
(9, 'log');

INSERT INTO `fields` (`id`, `resource_id`, `name`, `label`) VALUES
(1, 1, '*', '*.*'),
(2, 2, '*', 'products.*'),
(3, 2, 'id', 'products.id'),
(4, 2, 'name', 'products.name'),
(5, 2, 'price', 'products.price'),
(6, 2, 'categories', 'products.categories'),
(7, 2, 'owners', 'products.owners'),
(8, 3, '*', 'categories.*'),
(9, 3, 'id', 'categories.id'),
(10, 3, 'name', 'categories.name'),
(11, 3, 'products', 'categories.products'),
(12, 4, '*', 'users.*'),
(13, 4, 'id', 'users.id'),
(14, 4, 'username', 'users.username'),
(15, 4, 'password', 'users.password'),
(16, 4, 'roles', 'users.roles'),
(17, 4, 'products', 'users.products'),
(18, 5, '*', 'roles.*'),
(19, 5, 'id', 'roles.id'),
(20, 5, 'name', 'roles.name'),
(21, 5, 'users', 'roles.users'),
(22, 6, '*', 'permissions.*'),
(23, 6, 'id', 'permissions.id'),
(24, 6, 'field_id', 'permissions.field_id'),
(25, 6, 'can_select', 'permissions.can_select'),
(26, 6, 'can_insert', 'permissions.can_insert'),
(27, 6, 'can_update', 'permissions.can_update'),
(28, 6, 'can_delete', 'permissions.can_delete'),
(29, 6, 'roles', 'permissions.roles'),
(30, 6, 'users', 'permissions.users'),
(31, 7, '*', 'sections.*'),
(32, 7, 'id', 'sections.id'),
(33, 7, 'name', 'sections.name'),
(34, 8, '*', 'fields.*'),
(35, 8, 'id', 'fields.id'),
(36, 8, 'resource_id', 'fields.resource_id'),
(37, 8, 'name', 'fields.name'),
(38, 8, 'label', 'fields.label'),
(39, 9, '*', 'log.*'),
(40, 9, 'id', 'log.id'),
(41, 9, 'created_at', 'log.created_at'),
(42, 9, 'user_id', 'log.user_id'),
(43, 9, 'username', 'log.username'),
(44, 9, 'table_name', 'log.table_name'),
(45, 9, 'row_key', 'log.row_key'),
(46, 9, 'action', 'log.action'),
(47, 9, 'old_values', 'log.old_values'),
(48, 9, 'new_values', 'log.new_values');

INSERT INTO `permissions` (`id`, `field_id`, `can_select`, `can_insert`, `can_update`, `can_delete`) VALUES
-- admin: everything
(1, 1, 'all', 'all', 'all', 'all'),
-- visitors read products and categories, but not who is responsible
(2, 2, 'all', NULL, NULL, NULL),
(3, 7, 'no', NULL, NULL, NULL),
(4, 8, 'all', NULL, NULL, NULL),
-- signed in: own account, names of others and of roles, own password
(5, 7, 'all', NULL, NULL, NULL),
(6, 12, 'own', NULL, NULL, NULL),
(7, 13, 'all', NULL, NULL, NULL),
(8, 14, 'all', NULL, NULL, NULL),
(9, 15, NULL, NULL, 'own', NULL),
(10, 20, 'all', NULL, NULL, NULL),
-- editor: any product and category; no deleting
(11, 2, NULL, 'all', 'all', NULL),
(12, 8, NULL, 'all', 'all', NULL),
-- user: own products, but the price cannot be changed afterwards
(13, 2, NULL, 'own', 'own', 'own'),
(14, 5, NULL, NULL, 'no', NULL),
-- single users: Steve may change prices, Adam may not delete
(15, 5, NULL, NULL, 'own', NULL),
(16, 2, NULL, NULL, NULL, 'no');

INSERT INTO `role_permissions` (`role_id`, `permission_id`) VALUES
(1, 1),
(4, 2),
(4, 3),
(4, 4),
(5, 5),
(5, 6),
(5, 7),
(5, 8),
(5, 9),
(5, 10),
(2, 11),
(2, 12),
(3, 13),
(3, 14);

INSERT INTO `user_permissions` (`user_id`, `permission_id`) VALUES
(4, 15),
(5, 16);

COMMIT;

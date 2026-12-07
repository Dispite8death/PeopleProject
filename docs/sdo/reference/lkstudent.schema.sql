-- Справочная структура внешней таблицы, переданная пользователем со слов Копченко 07.12.2026.
-- Это НЕ миграция PeopleProject и НЕ команда на изменение внешней/локальной рабочей БД.
-- Подключение и выполнение не производились. Персональных записей и доступов здесь нет.
-- В исходном сообщении после COLLATE стоял «!», здесь заменён на SQL-терминатор «;».
-- Назначение guid и связь полей с личностью ЛК пока не подтверждены.
CREATE TABLE `lkstudent` (
  `id` int NOT NULL AUTO_INCREMENT,
  `zachetka` varchar(45) DEFAULT NULL,
  `surname` varchar(45) DEFAULT NULL,
  `name` varchar(45) DEFAULT NULL,
  `patronymic` varchar(45) DEFAULT NULL,
  `email` varchar(45) DEFAULT NULL,
  `phone_number` varchar(30) NOT NULL,
  `group` varchar(15) DEFAULT NULL,
  `guid` varchar(64) DEFAULT NULL,
  `faculty` varchar(64) DEFAULT NULL,
  `form_training` varchar(45) DEFAULT NULL,
  `direction` varchar(64) DEFAULT NULL,
  `profile` varchar(64) DEFAULT NULL,
  `period` varchar(16) DEFAULT NULL,
  `is_aspirant` varchar(1) DEFAULT '0',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2048 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

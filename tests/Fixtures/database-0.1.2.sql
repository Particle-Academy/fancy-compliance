-- The database fancy-compliance 0.1.2 leaves behind: made by running that release, not by hand.
CREATE TABLE "users" ("id" integer primary key autoincrement not null, "name" varchar not null);
CREATE TABLE "migrations" ("id" integer primary key autoincrement not null, "migration" varchar not null, "batch" integer not null);
CREATE TABLE "fancy_compliance_consents" ("id" integer primary key autoincrement not null, "subject_type" varchar not null, "subject_id" varchar not null, "action" varchar not null, "granted" text not null, "refused" text not null, "policy_version" varchar not null, "source" varchar not null, "linked_from" varchar, "created_at" datetime not null);
CREATE INDEX "fancy_compliance_subject_latest" on "fancy_compliance_consents" ("subject_type", "subject_id", "id");
CREATE INDEX "fancy_compliance_created_at" on "fancy_compliance_consents" ("created_at");
insert into migrations (id, migration, batch) values ('1', '2026_11_05_000000_create_fancy_compliance_consents_table', '1');
insert into users (id, name) values ('1', 'Ada');
insert into users (id, name) values ('2', 'Bob');
insert into fancy_compliance_consents (id, subject_type, subject_id, action, granted, refused, policy_version, source, linked_from, created_at) values ('1', 'guest', '388b83499b2f0848812f0129341488978213232cab4f3a7e0d29239ff430ab37', 'decision', '["necessary","analytics"]', '["marketing"]', '1', 'banner', null, '2026-11-06 09:00:00');
insert into fancy_compliance_consents (id, subject_type, subject_id, action, granted, refused, policy_version, source, linked_from, created_at) values ('2', 'user', '1', 'link', '["necessary","analytics"]', '["marketing"]', '1', 'login', '388b83499b2f0848812f0129341488978213232cab4f3a7e0d29239ff430ab37', '2026-11-06 09:05:00');
insert into fancy_compliance_consents (id, subject_type, subject_id, action, granted, refused, policy_version, source, linked_from, created_at) values ('3', 'user', '1', 'withdrawal', '["necessary"]', '["analytics","marketing"]', '1', 'preferences', null, '2026-11-07 10:00:00');
insert into fancy_compliance_consents (id, subject_type, subject_id, action, granted, refused, policy_version, source, linked_from, created_at) values ('4', 'user', '2', 'decision', '["necessary","marketing"]', '["analytics"]', '1', 'banner', null, '2026-11-07 10:00:00');

<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Nullable Spanish (es) fields next to en in every localized entity, scoped slug_es indexes (additive)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_category ADD slug_es VARCHAR(160) DEFAULT NULL, ADD title_es VARCHAR(255) DEFAULT NULL, ADD lead_es LONGTEXT DEFAULT NULL, ADD faq_es JSON DEFAULT NULL, ADD desc_es LONGTEXT DEFAULT NULL, ADD desc2_es LONGTEXT DEFAULT NULL, ADD desc3_es LONGTEXT DEFAULT NULL, ADD meta_title_es VARCHAR(255) DEFAULT NULL, ADD meta_desc_es LONGTEXT DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_svc_cat_site_slug_es ON service_category (site_id, slug_es)');
        $this->addSql('ALTER TABLE service_category_city ADD title_es VARCHAR(255) DEFAULT NULL, ADD meta_title_es VARCHAR(255) DEFAULT NULL, ADD meta_desc_es LONGTEXT DEFAULT NULL, ADD desc_es LONGTEXT DEFAULT NULL, ADD desc2_es LONGTEXT DEFAULT NULL, ADD desc3_es LONGTEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE service_city ADD address_es VARCHAR(255) DEFAULT NULL, ADD about_where_es LONGTEXT DEFAULT NULL, ADD price_note_es VARCHAR(255) DEFAULT NULL, ADD name_nom_es VARCHAR(64) DEFAULT NULL, ADD meta_title_es VARCHAR(255) DEFAULT NULL, ADD meta_desc_es LONGTEXT DEFAULT NULL, ADD intro_title_es VARCHAR(255) DEFAULT NULL, ADD intro_text_es LONGTEXT DEFAULT NULL, ADD text2_es LONGTEXT DEFAULT NULL, ADD text3_es LONGTEXT DEFAULT NULL, ADD faq_es JSON DEFAULT NULL, ADD about_es LONGTEXT DEFAULT NULL, ADD districts_intro_es LONGTEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE service_district ADD slug_es VARCHAR(64) DEFAULT NULL, ADD group_es VARCHAR(128) DEFAULT NULL, ADD name_es VARCHAR(128) DEFAULT NULL, ADD title_es VARCHAR(255) DEFAULT NULL, ADD lead_es LONGTEXT DEFAULT NULL, ADD desc_es LONGTEXT DEFAULT NULL, ADD meta_title_es VARCHAR(255) DEFAULT NULL, ADD meta_desc_es LONGTEXT DEFAULT NULL, ADD sub_areas_es LONGTEXT DEFAULT NULL, ADD faq_es JSON DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_svc_district_city_slug_es ON service_district (city_id, slug_es)');
        $this->addSql('ALTER TABLE service_item ADD slug_es VARCHAR(160) DEFAULT NULL, ADD title_es VARCHAR(255) DEFAULT NULL, ADD lead_es LONGTEXT DEFAULT NULL, ADD desc_es LONGTEXT DEFAULT NULL, ADD desc2_es LONGTEXT DEFAULT NULL, ADD desc3_es LONGTEXT DEFAULT NULL, ADD tab_title_es VARCHAR(255) DEFAULT NULL, ADD name_es VARCHAR(255) DEFAULT NULL, ADD meta_title_es VARCHAR(255) DEFAULT NULL, ADD meta_desc_es LONGTEXT DEFAULT NULL, ADD faq_es JSON DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_svc_item_site_slug_es ON service_item (site_id, slug_es)');
        $this->addSql('ALTER TABLE service_item_city ADD title_es VARCHAR(255) DEFAULT NULL, ADD meta_title_es VARCHAR(255) DEFAULT NULL, ADD meta_desc_es LONGTEXT DEFAULT NULL, ADD desc2_es LONGTEXT DEFAULT NULL, ADD desc3_es LONGTEXT DEFAULT NULL, ADD tab_title_es VARCHAR(255) DEFAULT NULL, ADD lead_es LONGTEXT DEFAULT NULL, ADD desc_es LONGTEXT DEFAULT NULL, ADD faq_es JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE service_page ADD slug_es VARCHAR(160) DEFAULT NULL, ADD title_es VARCHAR(255) DEFAULT NULL, ADD lead_es LONGTEXT DEFAULT NULL, ADD desc_es LONGTEXT DEFAULT NULL, ADD meta_title_es VARCHAR(255) DEFAULT NULL, ADD meta_desc_es LONGTEXT DEFAULT NULL, ADD h1_es VARCHAR(255) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_svc_page_site_slug_es ON service_page (site_id, slug_es)');
        $this->addSql('ALTER TABLE service_page_image ADD caption_es VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE service_post ADD slug_es VARCHAR(160) DEFAULT NULL, ADD title_es VARCHAR(255) DEFAULT NULL, ADD lead_es LONGTEXT DEFAULT NULL, ADD desc_es LONGTEXT DEFAULT NULL, ADD meta_title_es VARCHAR(255) DEFAULT NULL, ADD meta_desc_es LONGTEXT DEFAULT NULL, ADD image_alt_es VARCHAR(255) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_svc_post_site_slug_es ON service_post (site_id, slug_es)');
        $this->addSql('ALTER TABLE service_price ADD name_es VARCHAR(255) DEFAULT NULL, ADD desc_es LONGTEXT DEFAULT NULL, ADD price_text_es VARCHAR(64) DEFAULT NULL, ADD unit_es VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE service_review ADD author_es VARCHAR(128) DEFAULT NULL, ADD text_es LONGTEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE service_site ADD brand_name_es VARCHAR(128) DEFAULT NULL, ADD about_title_es VARCHAR(255) DEFAULT NULL, ADD about_es LONGTEXT DEFAULT NULL, ADD privacy_es LONGTEXT DEFAULT NULL, ADD terms_es LONGTEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE service_team_member ADD name_es VARCHAR(128) DEFAULT NULL, ADD role_es VARCHAR(255) DEFAULT NULL, ADD desc_es LONGTEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE service_work ADD title_es VARCHAR(160) DEFAULT NULL, ADD caption_es VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_svc_cat_site_slug_es ON service_category');
        $this->addSql('ALTER TABLE service_category DROP slug_es, DROP title_es, DROP lead_es, DROP faq_es, DROP desc_es, DROP desc2_es, DROP desc3_es, DROP meta_title_es, DROP meta_desc_es');
        $this->addSql('ALTER TABLE service_category_city DROP title_es, DROP meta_title_es, DROP meta_desc_es, DROP desc_es, DROP desc2_es, DROP desc3_es');
        $this->addSql('ALTER TABLE service_city DROP address_es, DROP about_where_es, DROP price_note_es, DROP name_nom_es, DROP meta_title_es, DROP meta_desc_es, DROP intro_title_es, DROP intro_text_es, DROP text2_es, DROP text3_es, DROP faq_es, DROP about_es, DROP districts_intro_es');
        $this->addSql('DROP INDEX uniq_svc_district_city_slug_es ON service_district');
        $this->addSql('ALTER TABLE service_district DROP slug_es, DROP group_es, DROP name_es, DROP title_es, DROP lead_es, DROP desc_es, DROP meta_title_es, DROP meta_desc_es, DROP sub_areas_es, DROP faq_es');
        $this->addSql('DROP INDEX uniq_svc_item_site_slug_es ON service_item');
        $this->addSql('ALTER TABLE service_item DROP slug_es, DROP title_es, DROP lead_es, DROP desc_es, DROP desc2_es, DROP desc3_es, DROP tab_title_es, DROP name_es, DROP meta_title_es, DROP meta_desc_es, DROP faq_es');
        $this->addSql('ALTER TABLE service_item_city DROP title_es, DROP meta_title_es, DROP meta_desc_es, DROP desc2_es, DROP desc3_es, DROP tab_title_es, DROP lead_es, DROP desc_es, DROP faq_es');
        $this->addSql('DROP INDEX uniq_svc_page_site_slug_es ON service_page');
        $this->addSql('ALTER TABLE service_page DROP slug_es, DROP title_es, DROP lead_es, DROP desc_es, DROP meta_title_es, DROP meta_desc_es, DROP h1_es');
        $this->addSql('ALTER TABLE service_page_image DROP caption_es');
        $this->addSql('DROP INDEX uniq_svc_post_site_slug_es ON service_post');
        $this->addSql('ALTER TABLE service_post DROP slug_es, DROP title_es, DROP lead_es, DROP desc_es, DROP meta_title_es, DROP meta_desc_es, DROP image_alt_es');
        $this->addSql('ALTER TABLE service_price DROP name_es, DROP desc_es, DROP price_text_es, DROP unit_es');
        $this->addSql('ALTER TABLE service_review DROP author_es, DROP text_es');
        $this->addSql('ALTER TABLE service_site DROP brand_name_es, DROP about_title_es, DROP about_es, DROP privacy_es, DROP terms_es');
        $this->addSql('ALTER TABLE service_team_member DROP name_es, DROP role_es, DROP desc_es');
        $this->addSql('ALTER TABLE service_work DROP title_es, DROP caption_es');
    }
}

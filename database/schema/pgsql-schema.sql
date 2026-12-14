-- Prepared by scripts/prepare-pgsql-baseline.php
\set ON_ERROR_STOP on
BEGIN;
--
-- PostgreSQL database dump
--

\restrict rJn2cpQVGyeA6ehNmhhde17BtQEUjrXsWMLQcygFCBRcSyjJmnEJEBjE2nYpb6f

-- Dumped from database version 16.15 (Ubuntu 16.15-0ubuntu0.24.04.1)
-- Dumped by pg_dump version 16.15 (Ubuntu 16.15-0ubuntu0.24.04.1)

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Name: pg_trgm; Type: EXTENSION; Schema: -; Owner: -
--

CREATE EXTENSION IF NOT EXISTS pg_trgm WITH SCHEMA public;


--
-- Name: EXTENSION pg_trgm; Type: COMMENT; Schema: -; Owner: -
--




--
-- Name: unaccent; Type: EXTENSION; Schema: -; Owner: -
--

CREATE EXTENSION IF NOT EXISTS unaccent WITH SCHEMA public;


--
-- Name: EXTENSION unaccent; Type: COMMENT; Schema: -; Owner: -
--




--
-- Name: archive_recipe_ingredient_dependents(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.archive_recipe_ingredient_dependents() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    retired_revision bigint := NULLIF(current_setting('app.recipe_revision_id', true), '')::bigint;
    retire_reason text := COALESCE(NULLIF(current_setting('app.line_retire_reason', true), ''), 'line_removed');
BEGIN
    IF EXISTS (SELECT 1 FROM recipes WHERE id = OLD.recipe_id) THEN
        INSERT INTO archived_personal_ingredient_changes
            (original_id, user_id, recipe_id, recipe_ingredient_id, alternative_ingredient_id, note, source_recipe_revision_id, retired_in_revision_id, reason, original_created_at)
        SELECT id, user_id, recipe_id, recipe_ingredient_id, alternative_ingredient_id, note, source_recipe_revision_id, retired_revision, retire_reason, created_at
        FROM user_recipe_ingredient_changes WHERE recipe_ingredient_id = OLD.id;

        INSERT INTO archived_meal_plan_entry_substitutions
            (original_id, meal_plan_entry_id, recipe_id, recipe_ingredient_id, ingredient_substitution_id, replacement_ingredient_id, confirmed_by, confirmed_at, retired_in_revision_id, reason)
        SELECT id, meal_plan_entry_id, recipe_id, recipe_ingredient_id, ingredient_substitution_id, replacement_ingredient_id, confirmed_by, confirmed_at, retired_revision, retire_reason
        FROM meal_plan_entry_substitutions WHERE recipe_ingredient_id = OLD.id;
    END IF;

    RETURN OLD;
END;
$$;


--
-- Name: cooking_sessions_identity_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.cooking_sessions_identity_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    revision record;
BEGIN
    IF TG_OP = 'INSERT' THEN
        SELECT status, content_hash, media_snapshot_hash, published_at INTO revision
        FROM recipe_revisions WHERE id = NEW.recipe_revision_id AND recipe_id = NEW.recipe_id;
        IF NOT FOUND OR revision.status NOT IN ('retained', 'published', 'superseded')
           OR (revision.status <> 'retained' AND revision.published_at IS NULL)
           OR revision.content_hash IS DISTINCT FROM NEW.content_hash
           OR revision.media_snapshot_hash IS DISTINCT FROM NEW.media_snapshot_hash
           OR (NEW.access_scope = 'public' AND revision.status = 'retained') THEN
            RAISE EXCEPTION 'Cooking sessions require an exact immutable recipe revision.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
    ELSE
        IF NEW.id IS DISTINCT FROM OLD.id OR NEW.user_id IS DISTINCT FROM OLD.user_id
           OR NEW.recipe_id IS DISTINCT FROM OLD.recipe_id OR NEW.recipe_revision_id IS DISTINCT FROM OLD.recipe_revision_id
           OR NEW.request_key IS DISTINCT FROM OLD.request_key OR NEW.access_scope IS DISTINCT FROM OLD.access_scope
           OR NEW.content_hash IS DISTINCT FROM OLD.content_hash OR NEW.media_snapshot_hash IS DISTINCT FROM OLD.media_snapshot_hash THEN
            RAISE EXCEPTION 'Cooking session ownership and content identity are immutable.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        IF NEW.state IS DISTINCT FROM OLD.state OR NEW.servings IS DISTINCT FROM OLD.servings OR NEW.status IS DISTINCT FROM OLD.status THEN
            IF NEW.version <> OLD.version + 1 THEN
                RAISE EXCEPTION 'Cooking session changes must advance their version.' USING ERRCODE = 'integrity_constraint_violation';
            END IF;
        ELSIF NEW.version <> OLD.version THEN
            RAISE EXCEPTION 'An unchanged cooking session must keep its version.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;


--
-- Name: dietary_claim_audits_immutable(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.dietary_claim_audits_immutable() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
    BEGIN
        RAISE EXCEPTION 'dietary_claim_audits is append-only';
    END;
    $$;


--
-- Name: f_unaccent(text); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.f_unaccent(text) RETURNS text
    LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE
    AS $_$ SELECT public.unaccent('public.unaccent', $1) $_$;


--
-- Name: media_retained_identity_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.media_retained_identity_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF (NEW.source IS DISTINCT FROM OLD.source OR NEW.file_path IS DISTINCT FROM OLD.file_path OR NEW.url IS DISTINCT FROM OLD.url)
        AND EXISTS (SELECT 1 FROM recipe_revision_media WHERE media_id = OLD.id) THEN
        RAISE EXCEPTION 'Media % is retained by a recipe revision; its file or address cannot be replaced.', OLD.id USING ERRCODE = 'integrity_constraint_violation';
    END IF;

    RETURN NEW;
END;
$$;


--
-- Name: prevent_meal_plan_share_snapshot_mutation(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.prevent_meal_plan_share_snapshot_mutation() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
    BEGIN
        IF ROW(NEW.week_start, NEW.locale, NEW.timezone, NEW.snapshot_payload,
            NEW.schema_version, NEW.token_hash, NEW.expires_at, NEW.created_at)
            IS DISTINCT FROM
           ROW(OLD.week_start, OLD.locale, OLD.timezone, OLD.snapshot_payload,
            OLD.schema_version, OLD.token_hash, OLD.expires_at, OLD.created_at) THEN
            RAISE EXCEPTION 'Meal plan share snapshots are immutable';
        END IF;
        RETURN NEW;
    END;
    $$;


--
-- Name: recipe_component_line_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_component_line_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE family text; factor numeric;
BEGIN
    IF TG_OP = 'UPDATE' AND (NEW.line_uuid IS DISTINCT FROM OLD.line_uuid OR NEW.recipe_id <> OLD.recipe_id) THEN
        RAISE EXCEPTION 'Ingredient line identity is immutable.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF NEW.line_type = 'recipe' THEN
        IF NEW.prepared_unit_id IS NOT NULL THEN
            SELECT unit_type, base_conversion INTO family, factor FROM units WHERE id = NEW.prepared_unit_id FOR SHARE;
            IF family IN ('mass', 'volume') AND (factor IS NULL OR factor <= 0) THEN
                RAISE EXCEPTION 'Prepared product measurement units require a positive conversion factor.' USING ERRCODE = 'integrity_constraint_violation';
            END IF;
        END IF;
        PERFORM 1 FROM recipe_revisions WHERE id = NEW.component_recipe_revision_id
            AND recipe_id = NEW.component_recipe_id AND status IN ('published', 'superseded', 'retained') FOR SHARE;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'A component must reference a retained published revision.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        IF NEW.quantity_basis IN ('weight', 'volume') THEN
            SELECT unit_type, base_conversion INTO family, factor FROM units WHERE id = NEW.unit_id FOR SHARE;
            IF family IS DISTINCT FROM (CASE NEW.quantity_basis WHEN 'weight' THEN 'mass' ELSE 'volume' END) OR factor IS NULL OR factor <= 0 THEN
                RAISE EXCEPTION 'Component quantity units must match their measurement basis.' USING ERRCODE = 'integrity_constraint_violation';
            END IF;
        END IF;
    END IF;
    RETURN NEW;
END;
$$;


--
-- Name: recipe_content_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_content_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    guard_mode text;
    publisher text;
    owners bigint[] := ARRAY[]::bigint[];
    owner_id bigint;
BEGIN
    IF TG_TABLE_NAME = 'recipes' THEN
        IF NOT (
            NEW.prep_minutes IS DISTINCT FROM OLD.prep_minutes
            OR NEW.cook_minutes IS DISTINCT FROM OLD.cook_minutes
            OR NEW.rest_minutes IS DISTINCT FROM OLD.rest_minutes
            OR NEW.base_servings IS DISTINCT FROM OLD.base_servings
            OR NEW.difficulty IS DISTINCT FROM OLD.difficulty
        ) THEN
            RETURN NEW;
        END IF;
    END IF;

    SELECT value INTO guard_mode FROM recipe_revision_settings WHERE key = 'content_guard';
    guard_mode := COALESCE(guard_mode, 'monitor');

    IF guard_mode <> 'off' THEN
        publisher := current_setting('app.recipe_publisher', true);

        IF TG_OP IN ('UPDATE', 'DELETE') THEN
            owners := owners || recipe_content_owner(TG_TABLE_NAME, to_jsonb(OLD));
        END IF;

        IF TG_OP IN ('INSERT', 'UPDATE') THEN
            owners := owners || recipe_content_owner(TG_TABLE_NAME, to_jsonb(NEW));
        END IF;

        FOREACH owner_id IN ARRAY owners LOOP
            CONTINUE WHEN owner_id IS NULL OR (publisher IS NOT NULL AND publisher = owner_id::text);

            IF EXISTS (SELECT 1 FROM recipes WHERE id = owner_id AND status = 'published' AND visibility = 'public' AND deleted_at IS NULL) THEN
                IF guard_mode = 'enforce' THEN
                    RAISE EXCEPTION 'Published recipe % can only be changed through a reviewed revision (% on %).', owner_id, TG_OP, TG_TABLE_NAME USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RAISE WARNING 'recipe_content_guard: unreviewed % on % for published recipe %', TG_OP, TG_TABLE_NAME, owner_id;
            END IF;
        END LOOP;
    END IF;

    IF TG_OP = 'DELETE' THEN
        RETURN OLD;
    END IF;

    RETURN NEW;
END;
$$;


--
-- Name: recipe_content_owner(text, jsonb); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_content_owner(tbl text, r jsonb) RETURNS bigint
    LANGUAGE plpgsql STABLE
    AS $$
BEGIN
    RETURN CASE tbl
        WHEN 'recipes' THEN (r->>'id')::bigint
        WHEN 'recipe_ingredient_translations' THEN (SELECT recipe_id FROM recipe_ingredients WHERE id = (r->>'recipe_ingredient_id')::bigint)
        WHEN 'recipe_step_translations' THEN (SELECT recipe_id FROM recipe_steps WHERE id = (r->>'recipe_step_id')::bigint)
        WHEN 'recipe_step_media' THEN (SELECT recipe_id FROM recipe_steps WHERE id = (r->>'recipe_step_id')::bigint)
        WHEN 'ingredient_group_translations' THEN (SELECT recipe_id FROM ingredient_groups WHERE id = (r->>'ingredient_group_id')::bigint)
        ELSE (r->>'recipe_id')::bigint
    END;
END;
$$;


--
-- Name: recipe_derivation_provenance_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_derivation_provenance_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    source_id bigint;
BEGIN
    IF TG_OP = 'TRUNCATE' THEN
        RAISE EXCEPTION 'Permanent provenance cannot be truncated.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF TG_OP = 'DELETE' THEN
        IF EXISTS (SELECT 1 FROM recipes WHERE id = OLD.recipe_id) THEN
            RAISE EXCEPTION 'Provenance cannot be removed from a retained recipe.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        RETURN OLD;
    END IF;
    IF TG_OP = 'UPDATE' THEN
        IF to_jsonb(NEW) - 'updated_at' IS DISTINCT FROM to_jsonb(OLD) - 'updated_at' THEN
            RAISE EXCEPTION 'Original provenance is immutable.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF NEW.provenance_version <> 1 THEN
        RAISE EXCEPTION 'New derivations require complete provenance.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    SELECT derived_from_recipe_id INTO source_id FROM recipes WHERE id = NEW.recipe_id;
    IF source_id IS NULL OR NOT EXISTS (
        SELECT 1 FROM recipe_revisions WHERE id = NEW.source_recipe_revision_id AND recipe_id = source_id AND status IN ('published', 'superseded')
    ) THEN
        RAISE EXCEPTION 'Provenance must reference the source recipe revision.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    PERFORM 1 FROM recipe_reuse_permissions WHERE id = NEW.source_permission_evidence_id FOR SHARE;
    IF NOT EXISTS (
        SELECT 1 FROM recipe_reuse_permissions p WHERE p.id = NEW.source_permission_evidence_id
            AND p.recipe_id = source_id AND p.recipe_revision_id = NEW.source_recipe_revision_id
            AND p.verification_status = 'verified' AND p.mode <> 'none' AND p.suspended_at IS NULL
            AND p.rights_basis = NEW.source_rights_basis
    ) THEN
        RAISE EXCEPTION 'Provenance requires matching verified reuse evidence.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM recipes WHERE id = NEW.recipe_id AND author_id = NEW.created_by) THEN
        RAISE EXCEPTION 'The variation creator must own the new recipe.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NEW;
END;
$$;


--
-- Name: recipe_derivation_requires_provenance(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_derivation_requires_provenance() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM recipes r WHERE r.id = NEW.id AND r.derived_from_recipe_id IS NOT NULL
        AND NOT EXISTS (SELECT 1 FROM recipe_derivations d WHERE d.recipe_id = r.id)) THEN
        RAISE EXCEPTION 'A derived recipe requires permanent provenance.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NULL;
END;
$$;


--
-- Name: recipe_derivation_source_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_derivation_source_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF TG_OP = 'UPDATE' AND NEW.derived_from_recipe_id IS DISTINCT FROM OLD.derived_from_recipe_id THEN
        RAISE EXCEPTION 'A recipe source cannot be changed or unlinked.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF TG_OP = 'INSERT' AND NEW.derived_from_recipe_id IS NOT NULL THEN
        PERFORM 1 FROM recipes WHERE id = NEW.derived_from_recipe_id FOR UPDATE;
        IF NOT EXISTS (SELECT 1 FROM recipes WHERE id = NEW.derived_from_recipe_id AND derived_from_recipe_id IS NULL) THEN
            RAISE EXCEPTION 'Recursive variations are not supported.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;


--
-- Name: recipe_retained_dependencies_on_insert(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_retained_dependencies_on_insert() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    INSERT INTO recipe_revision_dependencies
        (recipe_revision_id, line_uuid, component_recipe_id, component_recipe_revision_id, created_at, updated_at)
    SELECT NEW.id, (line->>'line_uuid')::uuid, (line->>'component_recipe_id')::bigint,
        (line->>'component_recipe_revision_id')::bigint, NOW(), NOW()
    FROM jsonb_array_elements(COALESCE(NEW.payload->'ingredients', '[]'::jsonb)) AS line
    WHERE line->>'line_type' = 'recipe';
    RETURN NEW;
END;
$$;


--
-- Name: recipe_retained_revision_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_retained_revision_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF OLD.status = 'retained' AND (TG_OP = 'DELETE' OR NEW IS DISTINCT FROM OLD) THEN
        RAISE EXCEPTION 'Private retained revisions are immutable.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$$;


--
-- Name: recipe_reuse_permission_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_reuse_permission_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF TG_OP IN ('DELETE', 'TRUNCATE') THEN
        RAISE EXCEPTION 'Rights evidence is retained history.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF TG_OP = 'UPDATE' THEN
        IF (to_jsonb(NEW) - ARRAY['suspended_at', 'suspended_by', 'suspension_reason', 'updated_at'])
            IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['suspended_at', 'suspended_by', 'suspension_reason', 'updated_at'])
            OR OLD.suspended_at IS NOT NULL THEN
            RAISE EXCEPTION 'Create a new rights version; historical evidence cannot be rewritten.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        RETURN NEW;
    END IF;
    PERFORM 1 FROM recipes WHERE id = NEW.recipe_id FOR UPDATE;
    IF NOT EXISTS (SELECT 1 FROM recipe_revisions WHERE id = NEW.recipe_revision_id AND recipe_id = NEW.recipe_id AND status IN ('published', 'superseded')) THEN
        RAISE EXCEPTION 'Rights evidence must identify a retained published source revision.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF NEW.supersedes_id IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM recipe_reuse_permissions WHERE id = NEW.supersedes_id AND recipe_id = NEW.recipe_id
    ) THEN
        RAISE EXCEPTION 'Rights versions must belong to the same source recipe.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NEW;
END;
$$;


--
-- Name: recipe_revision_audits_append_only(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_revision_audits_append_only() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF EXISTS (SELECT 1 FROM recipes WHERE id = OLD.recipe_id) THEN
            RAISE EXCEPTION 'Recipe revision audit records cannot be deleted.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;

        RETURN OLD;
    END IF;

    IF to_jsonb(NEW) - 'recipe_revision_id' IS DISTINCT FROM to_jsonb(OLD) - 'recipe_revision_id' OR NEW.recipe_revision_id IS NOT NULL THEN
        RAISE EXCEPTION 'Recipe revision audit records cannot be changed.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;

    RETURN NEW;
END;
$$;


--
-- Name: recipe_revision_dependency_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_revision_dependency_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE parent_id bigint; parent_status text;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        SELECT recipe_id, status INTO parent_id, parent_status FROM recipe_revisions WHERE id = OLD.recipe_revision_id FOR SHARE;
        IF parent_status <> 'draft' THEN
            RAISE EXCEPTION 'Retained recipe dependencies are immutable.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
    END IF;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    SELECT recipe_id, status INTO parent_id, parent_status FROM recipe_revisions WHERE id = NEW.recipe_revision_id FOR SHARE;
    IF parent_status <> 'draft' AND NOT (TG_OP = 'INSERT' AND parent_status = 'retained' AND pg_trigger_depth() > 1) THEN
        RAISE EXCEPTION 'Dependencies must be recorded before the parent revision is frozen.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF parent_id = NEW.component_recipe_id THEN
        RAISE EXCEPTION 'A recipe cannot depend on itself.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    PERFORM 1 FROM recipe_revisions WHERE id = NEW.component_recipe_revision_id
        AND recipe_id = NEW.component_recipe_id AND status IN ('published', 'superseded', 'retained') FOR SHARE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'A dependency must reference a retained published revision.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NEW;
END;
$$;


--
-- Name: recipe_revisions_enforce_immutability(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_revisions_enforce_immutability() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'draft' AND EXISTS (SELECT 1 FROM recipes WHERE id = OLD.recipe_id) THEN
            RAISE EXCEPTION 'Recipe revision % is retained history and cannot be deleted.', OLD.id USING ERRCODE = 'integrity_constraint_violation';
        END IF;

        RETURN OLD;
    END IF;

    IF NEW.recipe_id <> OLD.recipe_id OR NEW.revision_number <> OLD.revision_number THEN
        RAISE EXCEPTION 'Recipe revision identity is immutable.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;

    IF OLD.status <> 'draft' AND (NEW.payload IS DISTINCT FROM OLD.payload OR NEW.content_hash <> OLD.content_hash OR NEW.schema_version <> OLD.schema_version) THEN
        RAISE EXCEPTION 'Recipe revision % content is frozen after it leaves draft.', OLD.id USING ERRCODE = 'integrity_constraint_violation';
    END IF;

    IF OLD.status <> 'draft' AND OLD.media_snapshot IS NOT NULL AND (NEW.media_snapshot IS DISTINCT FROM OLD.media_snapshot OR NEW.media_snapshot_hash IS DISTINCT FROM OLD.media_snapshot_hash) THEN
        RAISE EXCEPTION 'Recipe revision % media metadata is frozen after it leaves draft.', OLD.id USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF NEW.status <> OLD.status AND NOT (
        (OLD.status = 'draft' AND NEW.status IN ('in_review', 'published', 'retained'))
        OR (OLD.status = 'in_review' AND NEW.status IN ('published', 'rejected'))
        OR (OLD.status = 'published' AND NEW.status = 'superseded')
    ) THEN
        RAISE EXCEPTION 'Recipe revision cannot move from % to %.', OLD.status, NEW.status USING ERRCODE = 'integrity_constraint_violation';
    END IF;

    RETURN NEW;
END;
$$;


--
-- Name: recipe_step_group_translation_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_step_group_translation_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE
    owner_id bigint;
    group_id bigint;
    guard_mode text;
    publisher text;
BEGIN
    SELECT value INTO guard_mode FROM recipe_revision_settings WHERE key = 'content_guard';
    publisher := current_setting('app.recipe_publisher', true);
    FOR group_id IN SELECT DISTINCT id FROM unnest(ARRAY[
        CASE WHEN TG_OP <> 'INSERT' THEN OLD.recipe_step_group_id END,
        CASE WHEN TG_OP <> 'DELETE' THEN NEW.recipe_step_group_id END
    ]) AS groups(id) LOOP
        SELECT recipe_id INTO owner_id FROM recipe_step_groups WHERE id = group_id;
        IF COALESCE(guard_mode, 'monitor') <> 'off'
           AND owner_id::text IS DISTINCT FROM publisher
           AND EXISTS (SELECT 1 FROM recipes WHERE id = owner_id AND status = 'published' AND visibility = 'public' AND deleted_at IS NULL) THEN
            IF guard_mode = 'enforce' THEN
                RAISE EXCEPTION 'Published recipe % can only be changed through a reviewed revision.', owner_id USING ERRCODE = 'integrity_constraint_violation';
            END IF;
            RAISE WARNING 'recipe_content_guard: unreviewed % on % for published recipe %', TG_OP, TG_TABLE_NAME, owner_id;
        END IF;
    END LOOP;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$$;


--
-- Name: recipe_yield_measurement_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.recipe_yield_measurement_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE family text; factor numeric;
BEGIN
    SELECT unit_type, base_conversion INTO family, factor FROM units WHERE id = NEW.unit_id FOR SHARE;
    IF family IS DISTINCT FROM (CASE NEW.basis WHEN 'weight' THEN 'mass' ELSE 'volume' END) OR factor IS NULL OR factor <= 0 THEN
        RAISE EXCEPTION 'Recipe yield units must match their measurement basis and have a positive conversion factor.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NEW;
END;
$$;


--
-- Name: units_recipe_yield_guard(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.units_recipe_yield_guard() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
BEGIN
    IF (NEW.unit_type IS DISTINCT FROM OLD.unit_type OR NEW.base_conversion IS DISTINCT FROM OLD.base_conversion)
        AND (EXISTS (SELECT 1 FROM recipe_yields WHERE unit_id = OLD.id)
            OR EXISTS (SELECT 1 FROM recipe_ingredients WHERE line_type = 'recipe' AND (unit_id = OLD.id OR prepared_unit_id = OLD.id))
            OR EXISTS (SELECT 1 FROM recipe_revisions WHERE status <> 'draft'
                AND (COALESCE(payload->'units', '{}'::jsonb) ? OLD.id::text
                    OR payload->'ingredients' @> jsonb_build_array(jsonb_build_object('unit_id', OLD.id))
                    OR payload->'ingredients' @> jsonb_build_array(jsonb_build_object('prepared_unit_id', OLD.id))))) THEN
        RAISE EXCEPTION 'A unit used by recipe yields or components cannot change its measurement definition.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NEW;
END;
$$;


--
-- Name: variation_submission_freeze(); Type: FUNCTION; Schema: public; Owner: -
--

CREATE OR REPLACE FUNCTION public.variation_submission_freeze() RETURNS trigger
    LANGUAGE plpgsql
    AS $$
DECLARE rid bigint; old_id bigint; new_id bigint; publisher text;
BEGIN
    publisher := current_setting('app.recipe_publisher', true);
    IF TG_TABLE_NAME = 'recipe_revisions' THEN
        IF TG_OP = 'UPDATE' AND OLD.status <> 'draft' AND
            (NEW.publication_context IS DISTINCT FROM OLD.publication_context OR NEW.publication_context_hash IS DISTINCT FROM OLD.publication_context_hash) THEN
            RAISE EXCEPTION 'Publication declarations are frozen with the submitted revision.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        RETURN NEW;
    END IF;
    IF TG_OP <> 'INSERT' THEN
        IF TG_TABLE_NAME = 'recipe_derivation_translations' THEN
            SELECT recipe_id INTO old_id FROM recipe_derivations WHERE id = OLD.recipe_derivation_id;
        ELSE old_id := recipe_content_owner(TG_TABLE_NAME, to_jsonb(OLD)); END IF;
    END IF;
    IF TG_OP <> 'DELETE' THEN
        IF TG_TABLE_NAME = 'recipe_derivation_translations' THEN
            SELECT recipe_id INTO new_id FROM recipe_derivations WHERE id = NEW.recipe_derivation_id;
        ELSE new_id := recipe_content_owner(TG_TABLE_NAME, to_jsonb(NEW)); END IF;
    END IF;
    FOREACH rid IN ARRAY ARRAY[old_id, new_id] LOOP
        CONTINUE WHEN rid IS NULL;
        PERFORM 1 FROM recipes WHERE id = rid FOR UPDATE;
        IF publisher IS DISTINCT FROM rid::text AND EXISTS (
            SELECT 1 FROM recipes WHERE id = rid AND derived_from_recipe_id IS NOT NULL AND status = 'pending'
        ) THEN
            RAISE EXCEPTION 'A submitted variation is frozen until review or withdrawal.' USING ERRCODE = 'integrity_constraint_violation';
        END IF;
        IF TG_TABLE_NAME = 'recipes' AND TG_OP <> 'DELETE' THEN
            IF NEW.derived_from_recipe_id IS NOT NULL AND NEW.visibility = 'public' AND publisher IS DISTINCT FROM rid::text THEN
                RAISE EXCEPTION 'A variation can only be published by the revision publisher.' USING ERRCODE = 'integrity_constraint_violation';
            END IF;
        END IF;
    END LOOP;
    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
    RETURN NEW;
END;
$$;


SET default_tablespace = '';

SET default_table_access_method = heap;

--
-- Name: analytics_daily_metrics; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.analytics_daily_metrics (
    id bigint NOT NULL,
    metric_date date NOT NULL,
    metric_code character varying(64) NOT NULL,
    subject_type character varying(16) DEFAULT 'feature'::character varying NOT NULL,
    subject_id bigint DEFAULT '0'::bigint NOT NULL,
    method character varying(16) DEFAULT ''::character varying NOT NULL,
    locale character varying(2) DEFAULT ''::character varying NOT NULL,
    event_count bigint DEFAULT '0'::bigint NOT NULL
);


--
-- Name: analytics_daily_metrics_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.analytics_daily_metrics_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: analytics_daily_metrics_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.analytics_daily_metrics_id_seq OWNED BY public.analytics_daily_metrics.id;


--
-- Name: analytics_events; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.analytics_events (
    id bigint NOT NULL,
    dedup_key character(64) NOT NULL,
    metric_code character varying(64) NOT NULL,
    subject_type character varying(16) DEFAULT 'feature'::character varying NOT NULL,
    subject_id bigint DEFAULT '0'::bigint NOT NULL,
    recipe_revision_id bigint,
    method character varying(16) DEFAULT ''::character varying NOT NULL,
    locale character varying(2) NOT NULL,
    occurred_at timestamp(0) with time zone NOT NULL
);


--
-- Name: analytics_events_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.analytics_events_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: analytics_events_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.analytics_events_id_seq OWNED BY public.analytics_events.id;


--
-- Name: analytics_receipts; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.analytics_receipts (
    dedup_key character(64) NOT NULL,
    created_at timestamp(0) with time zone NOT NULL
);


--
-- Name: analytics_retention_state; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.analytics_retention_state (
    id smallint NOT NULL,
    raw_retained_from date NOT NULL
);


--
-- Name: archived_meal_plan_entry_substitutions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.archived_meal_plan_entry_substitutions (
    id bigint NOT NULL,
    original_id bigint NOT NULL,
    meal_plan_entry_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    recipe_ingredient_id bigint NOT NULL,
    ingredient_substitution_id bigint,
    replacement_ingredient_id bigint,
    confirmed_by bigint,
    confirmed_at timestamp(0) without time zone,
    retired_in_revision_id bigint,
    reason character varying(40) DEFAULT 'line_removed'::character varying NOT NULL,
    archived_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: archived_meal_plan_entry_substitutions_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.archived_meal_plan_entry_substitutions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: archived_meal_plan_entry_substitutions_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.archived_meal_plan_entry_substitutions_id_seq OWNED BY public.archived_meal_plan_entry_substitutions.id;


--
-- Name: archived_personal_ingredient_changes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.archived_personal_ingredient_changes (
    id bigint NOT NULL,
    original_id bigint NOT NULL,
    user_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    recipe_ingredient_id bigint NOT NULL,
    alternative_ingredient_id bigint,
    note text,
    source_recipe_revision_id bigint,
    retired_in_revision_id bigint,
    reason character varying(40) DEFAULT 'line_removed'::character varying NOT NULL,
    original_created_at timestamp(0) without time zone,
    archived_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: archived_personal_ingredient_changes_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.archived_personal_ingredient_changes_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: archived_personal_ingredient_changes_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.archived_personal_ingredient_changes_id_seq OWNED BY public.archived_personal_ingredient_changes.id;


--
-- Name: article_ingredient_links; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.article_ingredient_links (
    editorial_article_id bigint NOT NULL,
    ingredient_id bigint NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL
);


--
-- Name: article_recipe_links; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.article_recipe_links (
    editorial_article_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL
);


--
-- Name: article_tip_links; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.article_tip_links (
    editorial_article_id bigint NOT NULL,
    recipe_tip_id bigint NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL
);


--
-- Name: batch_cook_movements; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.batch_cook_movements (
    id bigint NOT NULL,
    batch_cook_id bigint NOT NULL,
    type character varying(20) NOT NULL,
    portions smallint NOT NULL,
    from_reserved boolean DEFAULT false NOT NULL,
    meal_plan_entry_id bigint,
    user_id bigint,
    idempotency_key character varying(100),
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT batch_cook_movements_portions_check CHECK ((portions >= 1)),
    CONSTRAINT batch_cook_movements_reserved_check CHECK ((((type)::text = 'consumed'::text) OR (NOT from_reserved))),
    CONSTRAINT batch_cook_movements_type_check CHECK (((type)::text = ANY ((ARRAY['prepared'::character varying, 'reserved'::character varying, 'released'::character varying, 'consumed'::character varying])::text[])))
);


--
-- Name: batch_cook_movements_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.batch_cook_movements_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: batch_cook_movements_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.batch_cook_movements_id_seq OWNED BY public.batch_cook_movements.id;


--
-- Name: batch_cooks; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.batch_cooks (
    id bigint NOT NULL,
    household_id bigint,
    created_by bigint,
    recipe_id bigint NOT NULL,
    source_entry_id bigint,
    cooked_on date NOT NULL,
    prepared_portions smallint NOT NULL,
    reserved_portions smallint DEFAULT '0'::smallint NOT NULL,
    consumed_portions smallint DEFAULT '0'::smallint NOT NULL,
    notes character varying(255),
    version integer DEFAULT 1 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    recipe_revision_id bigint,
    CONSTRAINT batch_cooks_balance_check CHECK (((reserved_portions + consumed_portions) <= prepared_portions)),
    CONSTRAINT batch_cooks_prepared_check CHECK (((prepared_portions >= 1) AND (prepared_portions <= 200)))
);


--
-- Name: batch_cooks_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.batch_cooks_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: batch_cooks_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.batch_cooks_id_seq OWNED BY public.batch_cooks.id;


--
-- Name: cache; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cache (
    key character varying(255) NOT NULL,
    value text NOT NULL,
    expiration bigint NOT NULL
);


--
-- Name: cache_locks; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cache_locks (
    key character varying(255) NOT NULL,
    owner character varying(255) NOT NULL,
    expiration bigint NOT NULL
);


--
-- Name: categories; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.categories (
    id bigint NOT NULL,
    code character varying(100) NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    parent_id bigint,
    media_id bigint,
    CONSTRAINT categories_parent_not_self_check CHECK (((parent_id IS NULL) OR (parent_id <> id)))
);


--
-- Name: categories_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.categories_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: categories_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.categories_id_seq OWNED BY public.categories.id;


--
-- Name: category_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.category_translations (
    id bigint NOT NULL,
    category_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    name character varying(150) NOT NULL,
    slug character varying(180) NOT NULL,
    description text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT category_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[]))),
    CONSTRAINT category_translations_slug_format_check CHECK ((((slug)::text = lower((slug)::text)) AND ((slug)::text ~ '^[^\s/?#]+$'::text)))
);


--
-- Name: category_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.category_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: category_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.category_translations_id_seq OWNED BY public.category_translations.id;


--
-- Name: contributor_requests; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.contributor_requests (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    message text,
    locale character varying(5) DEFAULT 'en'::character varying NOT NULL,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    rejection_reason text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT contributor_requests_status_check CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying, 'rejected'::character varying, 'cancelled'::character varying])::text[])))
);


--
-- Name: contributor_requests_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.contributor_requests_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: contributor_requests_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.contributor_requests_id_seq OWNED BY public.contributor_requests.id;


--
-- Name: cooking_record_photos; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cooking_record_photos (
    id bigint NOT NULL,
    cooking_record_id bigint NOT NULL,
    media_id bigint NOT NULL,
    is_published boolean DEFAULT false NOT NULL,
    moderation_status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    moderation_reason text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT cooking_record_photos_moderation_check CHECK (((moderation_status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying, 'rejected'::character varying])::text[]))),
    CONSTRAINT cooking_record_photos_rejected_check CHECK ((((moderation_status)::text <> 'rejected'::text) OR ((moderation_reason IS NOT NULL) AND (btrim(moderation_reason) <> ''::text))))
);


--
-- Name: cooking_record_photos_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.cooking_record_photos_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: cooking_record_photos_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.cooking_record_photos_id_seq OWNED BY public.cooking_record_photos.id;


--
-- Name: cooking_sessions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.cooking_sessions (
    id uuid NOT NULL,
    user_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    recipe_revision_id bigint NOT NULL,
    request_key uuid NOT NULL,
    content_hash character(64) NOT NULL,
    media_snapshot_hash character(64) NOT NULL,
    access_scope character varying(20) NOT NULL,
    servings numeric(8,2) NOT NULL,
    status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    version bigint DEFAULT '1'::bigint NOT NULL,
    state jsonb NOT NULL,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    CONSTRAINT cooking_sessions_values_check CHECK (((servings > (0)::numeric) AND (servings <= (1000)::numeric) AND (version > 0) AND ((status)::text = ANY ((ARRAY['active'::character varying, 'completed'::character varying])::text[])) AND ((access_scope)::text = ANY ((ARRAY['public'::character varying, 'restricted'::character varying])::text[])) AND (jsonb_typeof(state) = 'object'::text)))
);


--
-- Name: dietary_claim_audits; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.dietary_claim_audits (
    id bigint NOT NULL,
    dietary_claim_id bigint,
    recipe_id bigint NOT NULL,
    tag_id bigint NOT NULL,
    action character varying(20) NOT NULL,
    previous_status character varying(20),
    new_status character varying(20),
    actor_id bigint,
    verification_method character varying(40),
    evidence_reference jsonb,
    notes text,
    revision_hash character(64),
    rule_version smallint,
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    recipe_revision_id bigint
);


--
-- Name: dietary_claim_audits_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.dietary_claim_audits_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: dietary_claim_audits_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.dietary_claim_audits_id_seq OWNED BY public.dietary_claim_audits.id;


--
-- Name: difficulties; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.difficulties (
    id bigint NOT NULL,
    code character varying(20) NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: difficulties_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.difficulties_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: difficulties_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.difficulties_id_seq OWNED BY public.difficulties.id;


--
-- Name: difficulty_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.difficulty_translations (
    id bigint NOT NULL,
    difficulty_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    name character varying(100) NOT NULL,
    description text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT difficulty_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: difficulty_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.difficulty_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: difficulty_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.difficulty_translations_id_seq OWNED BY public.difficulty_translations.id;


--
-- Name: editorial_article_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.editorial_article_translations (
    id bigint NOT NULL,
    editorial_article_id bigint NOT NULL,
    locale character varying(2) NOT NULL,
    title character varying(255) DEFAULT ''::character varying NOT NULL,
    slug character varying(255),
    excerpt text,
    body text,
    seo_title character varying(255),
    seo_description character varying(255),
    hero_alt character varying(255),
    hero_caption character varying(255),
    CONSTRAINT article_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: editorial_article_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.editorial_article_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: editorial_article_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.editorial_article_translations_id_seq OWNED BY public.editorial_article_translations.id;


--
-- Name: editorial_article_versions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.editorial_article_versions (
    id bigint NOT NULL,
    editorial_article_id bigint NOT NULL,
    approved_by bigint,
    edit_version integer NOT NULL,
    snapshot jsonb NOT NULL,
    created_at timestamp(0) with time zone NOT NULL
);


--
-- Name: editorial_article_versions_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.editorial_article_versions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: editorial_article_versions_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.editorial_article_versions_id_seq OWNED BY public.editorial_article_versions.id;


--
-- Name: editorial_articles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.editorial_articles (
    id bigint NOT NULL,
    author_id bigint,
    category_id bigint,
    hero_media_id bigint,
    status character varying(20) DEFAULT 'draft'::character varying NOT NULL,
    featured boolean DEFAULT false NOT NULL,
    publish_at timestamp(0) with time zone,
    published_at timestamp(0) with time zone,
    edit_version integer DEFAULT 1 NOT NULL,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone
);


--
-- Name: editorial_articles_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.editorial_articles_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: editorial_articles_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.editorial_articles_id_seq OWNED BY public.editorial_articles.id;


--
-- Name: failed_jobs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.failed_jobs (
    id bigint NOT NULL,
    uuid character varying(255) NOT NULL,
    connection character varying(255) NOT NULL,
    queue character varying(255) NOT NULL,
    payload text NOT NULL,
    exception text NOT NULL,
    failed_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: failed_jobs_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.failed_jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: failed_jobs_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.failed_jobs_id_seq OWNED BY public.failed_jobs.id;


--
-- Name: household_invitations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.household_invitations (
    id bigint NOT NULL,
    household_id bigint NOT NULL,
    email character varying(254) NOT NULL,
    role character varying(20) NOT NULL,
    token_hash character(64) NOT NULL,
    invited_by bigint,
    expires_at timestamp(0) without time zone NOT NULL,
    accepted_at timestamp(0) without time zone,
    accepted_by bigint,
    revoked_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT household_invitations_email_lowercase_check CHECK (((email)::text = lower((email)::text))),
    CONSTRAINT household_invitations_role_check CHECK (((role)::text = ANY ((ARRAY['admin'::character varying, 'member'::character varying, 'viewer'::character varying])::text[])))
);


--
-- Name: household_invitations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.household_invitations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: household_invitations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.household_invitations_id_seq OWNED BY public.household_invitations.id;


--
-- Name: household_members; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.household_members (
    id bigint NOT NULL,
    household_id bigint NOT NULL,
    user_id bigint NOT NULL,
    role character varying(20) NOT NULL,
    joined_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT household_members_role_check CHECK (((role)::text = ANY ((ARRAY['owner'::character varying, 'admin'::character varying, 'member'::character varying, 'viewer'::character varying])::text[])))
);


--
-- Name: household_members_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.household_members_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: household_members_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.household_members_id_seq OWNED BY public.household_members.id;


--
-- Name: households; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.households (
    id bigint NOT NULL,
    name character varying(100) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: households_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.households_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: households_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.households_id_seq OWNED BY public.households.id;


--
-- Name: ingredient_aliases; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_aliases (
    id bigint NOT NULL,
    ingredient_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    alias character varying(255) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT ingredient_aliases_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[]))),
    CONSTRAINT ingredient_aliases_text_check CHECK ((((alias)::text = btrim((alias)::text)) AND (length((alias)::text) > 0)))
);


--
-- Name: ingredient_aliases_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_aliases_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_aliases_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_aliases_id_seq OWNED BY public.ingredient_aliases.id;


--
-- Name: ingredient_allergen_assessments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_allergen_assessments (
    id bigint NOT NULL,
    ingredient_id bigint NOT NULL,
    allergen_code character varying(50) NOT NULL,
    presence character varying(20) DEFAULT 'unknown'::character varying NOT NULL,
    verification_method character varying(40),
    evidence jsonb,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    review_notes text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT ingredient_allergen_assessments_code_check CHECK (((allergen_code)::text = ANY ((ARRAY['celery'::character varying, 'cereals_containing_gluten'::character varying, 'crustaceans'::character varying, 'eggs'::character varying, 'fish'::character varying, 'lupin'::character varying, 'milk'::character varying, 'molluscs'::character varying, 'mustard'::character varying, 'peanuts'::character varying, 'sesame'::character varying, 'soybeans'::character varying, 'sulphites'::character varying, 'tree_nuts'::character varying])::text[]))),
    CONSTRAINT ingredient_allergen_assessments_presence_check CHECK (((presence)::text = ANY ((ARRAY['contains'::character varying, 'may_contain'::character varying, 'not_present'::character varying, 'unknown'::character varying])::text[])))
);


--
-- Name: ingredient_allergen_assessments_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_allergen_assessments_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_allergen_assessments_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_allergen_assessments_id_seq OWNED BY public.ingredient_allergen_assessments.id;


--
-- Name: ingredient_catalog_group_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_catalog_group_translations (
    id bigint NOT NULL,
    ingredient_catalog_group_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    name character varying(150) NOT NULL,
    description text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT ingredient_catalog_group_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: ingredient_catalog_group_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_catalog_group_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_catalog_group_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_catalog_group_translations_id_seq OWNED BY public.ingredient_catalog_group_translations.id;


--
-- Name: ingredient_catalog_groups; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_catalog_groups (
    id bigint NOT NULL,
    code character varying(100) NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT ingredient_catalog_groups_code_check CHECK (((code)::text ~ '^[a-z0-9]+([_-][a-z0-9]+)*$'::text))
);


--
-- Name: ingredient_catalog_groups_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_catalog_groups_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_catalog_groups_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_catalog_groups_id_seq OWNED BY public.ingredient_catalog_groups.id;


--
-- Name: ingredient_components; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_components (
    id bigint NOT NULL,
    ingredient_id bigint NOT NULL,
    component_ingredient_id bigint,
    unresolved_component text,
    evidence jsonb,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT ingredient_components_not_self_check CHECK (((component_ingredient_id IS NULL) OR (component_ingredient_id <> ingredient_id))),
    CONSTRAINT ingredient_components_resolution_check CHECK ((((component_ingredient_id IS NOT NULL) AND (unresolved_component IS NULL)) OR ((component_ingredient_id IS NULL) AND (NULLIF(btrim(unresolved_component), ''::text) IS NOT NULL))))
);


--
-- Name: ingredient_components_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_components_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_components_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_components_id_seq OWNED BY public.ingredient_components.id;


--
-- Name: ingredient_dietary_assessments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_dietary_assessments (
    id bigint NOT NULL,
    ingredient_id bigint NOT NULL,
    tag_id bigint NOT NULL,
    outcome character varying(20) DEFAULT 'unknown'::character varying NOT NULL,
    verification_method character varying(40),
    evidence jsonb,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    rule_version smallint DEFAULT '1'::smallint NOT NULL,
    review_notes text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT ingredient_dietary_assessments_outcome_check CHECK (((outcome)::text = ANY ((ARRAY['compatible'::character varying, 'incompatible'::character varying, 'unknown'::character varying])::text[]))),
    CONSTRAINT ingredient_dietary_assessments_rule_version_positive_check CHECK ((rule_version > 0))
);


--
-- Name: ingredient_dietary_assessments_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_dietary_assessments_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_dietary_assessments_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_dietary_assessments_id_seq OWNED BY public.ingredient_dietary_assessments.id;


--
-- Name: ingredient_dietary_profiles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_dietary_profiles (
    id bigint NOT NULL,
    ingredient_id bigint NOT NULL,
    composition_status character varying(20) DEFAULT 'unknown'::character varying NOT NULL,
    origin_classification character varying(30) DEFAULT 'unknown'::character varying NOT NULL,
    evidence jsonb,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT ingredient_dietary_profiles_composition_status_check CHECK (((composition_status)::text = ANY ((ARRAY['complete'::character varying, 'incomplete'::character varying, 'unknown'::character varying])::text[]))),
    CONSTRAINT ingredient_dietary_profiles_origin_classification_check CHECK (((origin_classification)::text = ANY ((ARRAY['animal_flesh'::character varying, 'animal_derived_other'::character varying, 'not_animal_derived'::character varying, 'unknown'::character varying])::text[])))
);


--
-- Name: ingredient_dietary_profiles_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_dietary_profiles_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_dietary_profiles_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_dietary_profiles_id_seq OWNED BY public.ingredient_dietary_profiles.id;


--
-- Name: ingredient_group_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_group_translations (
    id bigint NOT NULL,
    ingredient_group_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    name character varying(150) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT ingredient_group_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: ingredient_group_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_group_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_group_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_group_translations_id_seq OWNED BY public.ingredient_group_translations.id;


--
-- Name: ingredient_groups; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_groups (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: ingredient_groups_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_groups_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_groups_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_groups_id_seq OWNED BY public.ingredient_groups.id;


--
-- Name: ingredient_media; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_media (
    id bigint NOT NULL,
    ingredient_id bigint NOT NULL,
    media_id bigint NOT NULL,
    thumbnail_media_id bigint,
    role character varying(20) DEFAULT 'gallery'::character varying NOT NULL,
    sort_order smallint DEFAULT '0'::smallint NOT NULL,
    rights_basis character varying(30) NOT NULL,
    rights_reference text NOT NULL,
    rights_confirmed_by bigint NOT NULL,
    rights_confirmed_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT ingredient_media_rights_basis_check CHECK (((rights_basis)::text = ANY ((ARRAY['own_work'::character varying, 'licensed'::character varying, 'permission'::character varying, 'public_domain'::character varying])::text[]))),
    CONSTRAINT ingredient_media_rights_reference_check CHECK ((length(btrim(rights_reference)) > 0)),
    CONSTRAINT ingredient_media_role_check CHECK (((role)::text = ANY ((ARRAY['primary'::character varying, 'gallery'::character varying])::text[]))),
    CONSTRAINT ingredient_media_sort_order_check CHECK ((sort_order >= 0)),
    CONSTRAINT ingredient_media_thumbnail_check CHECK (((thumbnail_media_id IS NULL) OR (thumbnail_media_id <> media_id)))
);


--
-- Name: ingredient_media_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_media_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_media_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_media_id_seq OWNED BY public.ingredient_media.id;


--
-- Name: ingredient_substitution_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_substitution_translations (
    id bigint NOT NULL,
    ingredient_substitution_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    explanation text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: ingredient_substitution_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_substitution_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_substitution_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_substitution_translations_id_seq OWNED BY public.ingredient_substitution_translations.id;


--
-- Name: ingredient_substitutions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_substitutions (
    id bigint NOT NULL,
    ingredient_id bigint NOT NULL,
    replacement_ingredient_id bigint NOT NULL,
    recipe_id bigint,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    validated_revision_id bigint,
    validated_at timestamp(0) without time zone,
    CONSTRAINT ingredient_substitutions_distinct_ingredients_check CHECK ((ingredient_id <> replacement_ingredient_id)),
    CONSTRAINT ingredient_substitutions_status_check CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'approved'::character varying, 'inactive'::character varying])::text[])))
);


--
-- Name: ingredient_substitutions_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_substitutions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_substitutions_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_substitutions_id_seq OWNED BY public.ingredient_substitutions.id;


--
-- Name: ingredient_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredient_translations (
    id bigint NOT NULL,
    ingredient_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    name character varying(255) NOT NULL,
    plural_name character varying(255),
    description text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    slug character varying(180),
    culinary_uses text,
    preparation_tips text,
    storage_tips text,
    CONSTRAINT ingredient_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[]))),
    CONSTRAINT ingredient_translations_slug_check CHECK (((slug IS NULL) OR (((slug)::text = lower((slug)::text)) AND ((slug)::text ~ '^[^\s/?#]+$'::text))))
);


--
-- Name: ingredient_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredient_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredient_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredient_translations_id_seq OWNED BY public.ingredient_translations.id;


--
-- Name: ingredients; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.ingredients (
    id bigint NOT NULL,
    code character varying(100) NOT NULL,
    default_unit_id bigint,
    is_active boolean DEFAULT true NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    catalog_group_id bigint
);


--
-- Name: ingredients_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.ingredients_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: ingredients_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.ingredients_id_seq OWNED BY public.ingredients.id;


--
-- Name: job_batches; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.job_batches (
    id character varying(255) NOT NULL,
    name character varying(255) NOT NULL,
    total_jobs integer NOT NULL,
    pending_jobs integer NOT NULL,
    failed_jobs integer NOT NULL,
    failed_job_ids text NOT NULL,
    options text,
    cancelled_at integer,
    created_at integer NOT NULL,
    finished_at integer
);


--
-- Name: jobs; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.jobs (
    id bigint NOT NULL,
    queue character varying(255) NOT NULL,
    payload text NOT NULL,
    attempts smallint NOT NULL,
    reserved_at integer,
    available_at integer NOT NULL,
    created_at integer NOT NULL
);


--
-- Name: jobs_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.jobs_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: jobs_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.jobs_id_seq OWNED BY public.jobs.id;


--
-- Name: meal_plan_entries; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.meal_plan_entries (
    id bigint NOT NULL,
    meal_plan_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    planned_on date NOT NULL,
    meal_type character varying(20) NOT NULL,
    servings smallint NOT NULL,
    notes character varying(255),
    added_by bigint,
    version integer DEFAULT 1 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    batch_cook_id bigint,
    consumed_at timestamp(0) without time zone,
    planned_recipe_revision_id bigint,
    CONSTRAINT meal_plan_entries_consumed_check CHECK (((consumed_at IS NULL) OR (batch_cook_id IS NOT NULL))),
    CONSTRAINT meal_plan_entries_meal_type_check CHECK (((meal_type)::text = ANY ((ARRAY['breakfast'::character varying, 'lunch'::character varying, 'dinner'::character varying, 'snack'::character varying])::text[]))),
    CONSTRAINT meal_plan_entries_servings_check CHECK (((servings >= 1) AND (servings <= 99)))
);


--
-- Name: meal_plan_entries_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.meal_plan_entries_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: meal_plan_entries_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.meal_plan_entries_id_seq OWNED BY public.meal_plan_entries.id;


--
-- Name: meal_plan_entry_component_modes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.meal_plan_entry_component_modes (
    id bigint NOT NULL,
    meal_plan_entry_id bigint NOT NULL,
    path character varying(255) NOT NULL,
    mode character varying(16) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: meal_plan_entry_component_modes_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.meal_plan_entry_component_modes_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: meal_plan_entry_component_modes_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.meal_plan_entry_component_modes_id_seq OWNED BY public.meal_plan_entry_component_modes.id;


--
-- Name: meal_plan_entry_substitutions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.meal_plan_entry_substitutions (
    id bigint NOT NULL,
    meal_plan_entry_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    recipe_ingredient_id bigint NOT NULL,
    ingredient_substitution_id bigint NOT NULL,
    replacement_ingredient_id bigint NOT NULL,
    confirmed_by bigint,
    confirmed_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: meal_plan_entry_substitutions_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.meal_plan_entry_substitutions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: meal_plan_entry_substitutions_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.meal_plan_entry_substitutions_id_seq OWNED BY public.meal_plan_entry_substitutions.id;


--
-- Name: meal_plan_shares; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.meal_plan_shares (
    id bigint NOT NULL,
    meal_plan_id bigint,
    created_by bigint,
    week_start date NOT NULL,
    locale character varying(2) NOT NULL,
    timezone character varying(64) DEFAULT 'UTC'::character varying NOT NULL,
    snapshot_payload jsonb NOT NULL,
    schema_version smallint DEFAULT '1'::smallint NOT NULL,
    token_hash character(64) NOT NULL,
    expires_at timestamp(0) with time zone NOT NULL,
    revoked_at timestamp(0) with time zone,
    last_accessed_at timestamp(0) with time zone,
    access_count integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone
);


--
-- Name: meal_plan_shares_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.meal_plan_shares_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: meal_plan_shares_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.meal_plan_shares_id_seq OWNED BY public.meal_plan_shares.id;


--
-- Name: meal_plan_template_entries; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.meal_plan_template_entries (
    id bigint NOT NULL,
    meal_plan_template_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    day_of_week smallint NOT NULL,
    meal_type character varying(20) NOT NULL,
    servings smallint NOT NULL,
    notes character varying(255),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT meal_plan_template_entries_day_check CHECK (((day_of_week >= 1) AND (day_of_week <= 7))),
    CONSTRAINT meal_plan_template_entries_meal_type_check CHECK (((meal_type)::text = ANY ((ARRAY['breakfast'::character varying, 'lunch'::character varying, 'dinner'::character varying, 'snack'::character varying])::text[]))),
    CONSTRAINT meal_plan_template_entries_servings_check CHECK (((servings >= 1) AND (servings <= 99)))
);


--
-- Name: meal_plan_template_entries_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.meal_plan_template_entries_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: meal_plan_template_entries_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.meal_plan_template_entries_id_seq OWNED BY public.meal_plan_template_entries.id;


--
-- Name: meal_plan_templates; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.meal_plan_templates (
    id bigint NOT NULL,
    household_id bigint,
    created_by bigint,
    name character varying(100) NOT NULL,
    version integer DEFAULT 1 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: meal_plan_templates_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.meal_plan_templates_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: meal_plan_templates_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.meal_plan_templates_id_seq OWNED BY public.meal_plan_templates.id;


--
-- Name: meal_plans; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.meal_plans (
    id bigint NOT NULL,
    household_id bigint,
    created_by bigint,
    week_start date NOT NULL,
    name character varying(100),
    version integer DEFAULT 1 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT meal_plans_week_start_monday_check CHECK ((EXTRACT(isodow FROM week_start) = (1)::numeric))
);


--
-- Name: meal_plans_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.meal_plans_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: meal_plans_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.meal_plans_id_seq OWNED BY public.meal_plans.id;


--
-- Name: media; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.media (
    id bigint NOT NULL,
    disk character varying(50) DEFAULT 'public'::character varying NOT NULL,
    file_path character varying(512),
    url character varying(2048),
    mime_type character varying(100),
    file_size bigint,
    width integer,
    height integer,
    credit character varying(255),
    credit_url character varying(2048),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    media_type character varying(20) DEFAULT 'image'::character varying NOT NULL,
    source character varying(20) DEFAULT 'local'::character varying NOT NULL,
    CONSTRAINT media_dimensions_valid_check CHECK ((((width IS NULL) OR ((width > 0) AND (width <= 6000))) AND ((height IS NULL) OR ((height > 0) AND (height <= 6000))))),
    CONSTRAINT media_embed_url_check CHECK ((((source)::text <> 'embed'::text) OR ((url)::text ~ '^https://(www[.]youtube-nocookie[.]com/embed/[A-Za-z0-9_-]{11}|player[.]vimeo[.]com/video/[0-9]+)$'::text))),
    CONSTRAINT media_file_size_check CHECK (((file_size IS NULL) OR ((file_size > 0) AND (file_size <= 10485760)))),
    CONSTRAINT media_mime_type_check CHECK (((((media_type)::text = 'image'::text) AND ((mime_type IS NULL) OR ((mime_type)::text = ANY ((ARRAY['image/jpeg'::character varying, 'image/png'::character varying, 'image/webp'::character varying])::text[])))) OR (((media_type)::text = 'video'::text) AND ((mime_type)::text = 'video/embed'::text)))),
    CONSTRAINT media_source_check CHECK (((((source)::text = 'local'::text) AND ((disk)::text <> 'remote'::text) AND (file_path IS NOT NULL) AND (url IS NULL)) OR (((source)::text = ANY ((ARRAY['remote'::character varying, 'embed'::character varying])::text[])) AND ((disk)::text = 'remote'::text) AND (file_path IS NULL) AND (url IS NOT NULL)))),
    CONSTRAINT media_source_type_check CHECK (((((source)::text = ANY ((ARRAY['local'::character varying, 'remote'::character varying])::text[])) AND ((media_type)::text = 'image'::text)) OR (((source)::text = 'embed'::text) AND ((media_type)::text = 'video'::text)))),
    CONSTRAINT media_type_check CHECK (((media_type)::text = ANY ((ARRAY['image'::character varying, 'video'::character varying])::text[])))
);


--
-- Name: media_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.media_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: media_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.media_id_seq OWNED BY public.media.id;


--
-- Name: media_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.media_translations (
    id bigint NOT NULL,
    media_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    alt_text character varying(255) NOT NULL,
    caption text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT media_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: media_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.media_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: media_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.media_translations_id_seq OWNED BY public.media_translations.id;


--
-- Name: migrations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.migrations (
    id integer NOT NULL,
    migration character varying(255) NOT NULL,
    batch integer NOT NULL
);


--
-- Name: migrations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.migrations_id_seq
    AS integer
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: migrations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.migrations_id_seq OWNED BY public.migrations.id;


--
-- Name: model_has_permissions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.model_has_permissions (
    permission_id bigint NOT NULL,
    model_type character varying(255) NOT NULL,
    model_id bigint NOT NULL
);


--
-- Name: model_has_roles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.model_has_roles (
    role_id bigint NOT NULL,
    model_type character varying(255) NOT NULL,
    model_id bigint NOT NULL
);


--
-- Name: newsletter_campaign_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.newsletter_campaign_items (
    id bigint NOT NULL,
    newsletter_campaign_id bigint NOT NULL,
    recipe_id bigint,
    editorial_article_id bigint,
    recipe_tip_id bigint,
    sort_order integer DEFAULT 0 NOT NULL,
    CONSTRAINT newsletter_item_one_reference CHECK ((num_nonnulls(recipe_id, editorial_article_id, recipe_tip_id) = 1))
);


--
-- Name: newsletter_campaign_items_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.newsletter_campaign_items_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: newsletter_campaign_items_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.newsletter_campaign_items_id_seq OWNED BY public.newsletter_campaign_items.id;


--
-- Name: newsletter_campaigns; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.newsletter_campaigns (
    id bigint NOT NULL,
    author_id bigint,
    approved_by bigint,
    release_authorized_by bigint,
    name character varying(255) NOT NULL,
    status character varying(16) DEFAULT 'draft'::character varying NOT NULL,
    copy jsonb NOT NULL,
    approved_snapshot jsonb,
    send_key uuid,
    scheduled_at timestamp(0) with time zone,
    authorized_at timestamp(0) with time zone,
    sent_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone
);


--
-- Name: newsletter_campaigns_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.newsletter_campaigns_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: newsletter_campaigns_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.newsletter_campaigns_id_seq OWNED BY public.newsletter_campaigns.id;


--
-- Name: newsletter_consent_tokens; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.newsletter_consent_tokens (
    id bigint NOT NULL,
    newsletter_subscriber_id bigint NOT NULL,
    purpose character varying(16) NOT NULL,
    token_hash character(64) NOT NULL,
    expires_at timestamp(0) with time zone NOT NULL,
    used_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone
);


--
-- Name: newsletter_consent_tokens_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.newsletter_consent_tokens_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: newsletter_consent_tokens_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.newsletter_consent_tokens_id_seq OWNED BY public.newsletter_consent_tokens.id;


--
-- Name: newsletter_deliveries; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.newsletter_deliveries (
    id bigint NOT NULL,
    newsletter_campaign_id bigint NOT NULL,
    newsletter_subscriber_id bigint,
    locale character varying(2) NOT NULL,
    status character varying(16) DEFAULT 'queued'::character varying NOT NULL,
    attempts integer DEFAULT 0 NOT NULL,
    provider_message_id character varying(255),
    attempted_at timestamp(0) with time zone,
    sent_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone
);


--
-- Name: newsletter_deliveries_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.newsletter_deliveries_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: newsletter_deliveries_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.newsletter_deliveries_id_seq OWNED BY public.newsletter_deliveries.id;


--
-- Name: newsletter_subscribers; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.newsletter_subscribers (
    id bigint NOT NULL,
    email character varying(255),
    email_fingerprint character(64) NOT NULL,
    locale character varying(2) NOT NULL,
    status character varying(16) DEFAULT 'pending'::character varying NOT NULL,
    source character varying(32) NOT NULL,
    notice_version character varying(32) NOT NULL,
    confirmed_at timestamp(0) with time zone,
    unsubscribed_at timestamp(0) with time zone,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone,
    CONSTRAINT newsletter_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: newsletter_subscribers_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.newsletter_subscribers_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: newsletter_subscribers_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.newsletter_subscribers_id_seq OWNED BY public.newsletter_subscribers.id;


--
-- Name: notifications; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.notifications (
    id uuid NOT NULL,
    type character varying(255) NOT NULL,
    notifiable_type character varying(255) NOT NULL,
    notifiable_id bigint NOT NULL,
    data text NOT NULL,
    read_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: password_reset_tokens; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.password_reset_tokens (
    email character varying(255) NOT NULL,
    token character varying(255) NOT NULL,
    created_at timestamp(0) without time zone
);


--
-- Name: permissions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.permissions (
    id bigint NOT NULL,
    name character varying(255) NOT NULL,
    guard_name character varying(255) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: permissions_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.permissions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: permissions_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.permissions_id_seq OWNED BY public.permissions.id;


--
-- Name: plans; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.plans (
    id bigint NOT NULL,
    code character varying(50) NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    max_personal_recipes integer,
    max_active_shares_per_recipe integer,
    max_storage_mb integer,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT plans_max_active_shares_per_recipe_check CHECK (((max_active_shares_per_recipe IS NULL) OR (max_active_shares_per_recipe >= 0))),
    CONSTRAINT plans_max_personal_recipes_check CHECK (((max_personal_recipes IS NULL) OR (max_personal_recipes >= 0))),
    CONSTRAINT plans_max_storage_mb_check CHECK (((max_storage_mb IS NULL) OR (max_storage_mb >= 0)))
);


--
-- Name: plans_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.plans_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: plans_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.plans_id_seq OWNED BY public.plans.id;


--
-- Name: recipe_category; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_category (
    recipe_id bigint NOT NULL,
    category_id bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: recipe_cooking_records; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_cooking_records (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    recipe_revision_id bigint NOT NULL,
    cooking_session_id uuid,
    cooked_at timestamp(0) without time zone NOT NULL,
    personal_result_rating smallint,
    private_note text,
    servings_prepared smallint,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT cooking_records_result_rating_check CHECK (((personal_result_rating IS NULL) OR ((personal_result_rating >= 1) AND (personal_result_rating <= 5)))),
    CONSTRAINT cooking_records_servings_check CHECK (((servings_prepared IS NULL) OR (servings_prepared > 0)))
);


--
-- Name: recipe_cooking_records_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_cooking_records_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_cooking_records_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_cooking_records_id_seq OWNED BY public.recipe_cooking_records.id;


--
-- Name: recipe_derivation_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_derivation_translations (
    id bigint NOT NULL,
    recipe_derivation_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    change_summary text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT derivation_translation_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: recipe_derivation_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_derivation_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_derivation_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_derivation_translations_id_seq OWNED BY public.recipe_derivation_translations.id;


--
-- Name: recipe_derivations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_derivations (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    source_recipe_revision_id bigint,
    created_by bigint,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    provenance_version smallint DEFAULT 1 NOT NULL,
    source_title_snapshot text,
    source_author_snapshot text,
    source_url_snapshot text,
    source_license_snapshot jsonb,
    attribution_snapshot jsonb,
    source_rights_basis character varying(50),
    source_permission_reference text,
    source_permission_evidence_id bigint,
    idempotency_key uuid,
    request_fingerprint character(64),
    CONSTRAINT derivation_complete_check CHECK (((provenance_version = 0) OR ((created_by IS NOT NULL) AND (source_recipe_revision_id IS NOT NULL) AND (source_permission_evidence_id IS NOT NULL) AND (source_rights_basis IS NOT NULL) AND (length(btrim((source_rights_basis)::text)) > 0) AND (source_license_snapshot IS NOT NULL) AND (jsonb_typeof(source_license_snapshot) = 'object'::text) AND (attribution_snapshot IS NOT NULL) AND (jsonb_typeof(attribution_snapshot) = 'object'::text) AND (idempotency_key IS NOT NULL) AND (request_fingerprint IS NOT NULL)))),
    CONSTRAINT derivation_fingerprint_check CHECK (((request_fingerprint IS NULL) OR (request_fingerprint ~ '^[a-f0-9]{64}$'::text))),
    CONSTRAINT derivation_version_check CHECK ((provenance_version = ANY (ARRAY[0, 1])))
);


--
-- Name: recipe_derivations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_derivations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_derivations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_derivations_id_seq OWNED BY public.recipe_derivations.id;


--
-- Name: recipe_dietary_claims; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_dietary_claims (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    tag_id bigint NOT NULL,
    status character varying(20) DEFAULT 'suggested'::character varying NOT NULL,
    suggested_by bigint,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    verification_method character varying(40),
    evidence jsonb,
    revision_hash character(64) NOT NULL,
    rule_version smallint NOT NULL,
    review_notes text,
    suspended_at timestamp(0) without time zone,
    suspension_reason text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    recipe_revision_id bigint,
    CONSTRAINT recipe_dietary_claims_approval_complete_check CHECK ((((status)::text <> 'approved'::text) OR ((reviewed_by IS NOT NULL) AND (reviewed_at IS NOT NULL) AND (verification_method IS NOT NULL)))),
    CONSTRAINT recipe_dietary_claims_approved_needs_revision CHECK ((((status)::text <> 'approved'::text) OR (recipe_revision_id IS NOT NULL))),
    CONSTRAINT recipe_dietary_claims_no_self_review_check CHECK (((reviewed_by IS NULL) OR (suggested_by IS NULL) OR (reviewed_by <> suggested_by))),
    CONSTRAINT recipe_dietary_claims_status_check CHECK (((status)::text = ANY ((ARRAY['suggested'::character varying, 'approved'::character varying, 'rejected'::character varying, 'suspended'::character varying, 'invalidated'::character varying])::text[])))
);


--
-- Name: recipe_dietary_claims_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_dietary_claims_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_dietary_claims_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_dietary_claims_id_seq OWNED BY public.recipe_dietary_claims.id;


--
-- Name: recipe_favorites; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_favorites (
    user_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: recipe_ingredient_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_ingredient_translations (
    id bigint NOT NULL,
    recipe_ingredient_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    preparation_note character varying(255),
    quantity_text character varying(100),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT recipe_ingredient_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: recipe_ingredient_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_ingredient_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_ingredient_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_ingredient_translations_id_seq OWNED BY public.recipe_ingredient_translations.id;


--
-- Name: recipe_ingredients; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_ingredients (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    ingredient_id bigint,
    ingredient_group_id bigint,
    quantity numeric(12,4),
    quantity_max numeric(12,4),
    unit_id bigint,
    scaling_mode character varying(20) DEFAULT 'linear'::character varying NOT NULL,
    is_optional boolean DEFAULT false NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    line_uuid uuid DEFAULT gen_random_uuid() NOT NULL,
    line_type character varying(20) DEFAULT 'ingredient'::character varying NOT NULL,
    component_recipe_id bigint,
    component_recipe_revision_id bigint,
    quantity_basis character varying(20),
    shopping_mode character varying(20),
    prepared_ingredient_id bigint,
    prepared_quantity_per_batch numeric(12,4),
    prepared_unit_id bigint,
    CONSTRAINT recipe_ingredients_line_type_check CHECK (((((line_type)::text = 'ingredient'::text) AND (ingredient_id IS NOT NULL) AND (component_recipe_id IS NULL) AND (component_recipe_revision_id IS NULL) AND (quantity_basis IS NULL) AND (shopping_mode IS NULL) AND (prepared_ingredient_id IS NULL) AND (prepared_quantity_per_batch IS NULL) AND (prepared_unit_id IS NULL)) OR (((line_type)::text = 'recipe'::text) AND (ingredient_id IS NULL) AND (component_recipe_id IS NOT NULL) AND (component_recipe_revision_id IS NOT NULL) AND (component_recipe_id <> recipe_id) AND (quantity_basis IS NOT NULL) AND ((quantity_basis)::text = ANY ((ARRAY['whole_batch'::character varying, 'servings'::character varying, 'weight'::character varying, 'volume'::character varying])::text[])) AND (shopping_mode IS NOT NULL) AND ((shopping_mode)::text = ANY ((ARRAY['scratch'::character varying, 'prepared'::character varying])::text[])) AND (((quantity IS NOT NULL) AND (quantity > (0)::numeric)) OR ((quantity IS NULL) AND ((scaling_mode)::text = 'manual'::text))) AND (((quantity_basis)::text = ANY ((ARRAY['weight'::character varying, 'volume'::character varying])::text[])) OR (unit_id IS NULL))))),
    CONSTRAINT recipe_ingredients_prepared_mapping_check CHECK ((((prepared_ingredient_id IS NULL) AND (prepared_quantity_per_batch IS NULL) AND (prepared_unit_id IS NULL) AND ((shopping_mode)::text IS DISTINCT FROM 'prepared'::text)) OR ((prepared_ingredient_id IS NOT NULL) AND (prepared_quantity_per_batch IS NOT NULL) AND (prepared_quantity_per_batch > (0)::numeric)))),
    CONSTRAINT recipe_ingredients_quantity_max_valid_check CHECK (((quantity_max IS NULL) OR ((quantity IS NOT NULL) AND (quantity_max >= quantity)))),
    CONSTRAINT recipe_ingredients_quantity_nonnegative_check CHECK (((quantity IS NULL) OR (quantity >= (0)::numeric)))
);


--
-- Name: recipe_ingredients_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_ingredients_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_ingredients_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_ingredients_id_seq OWNED BY public.recipe_ingredients.id;


--
-- Name: recipe_media; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_media (
    recipe_id bigint NOT NULL,
    media_id bigint NOT NULL,
    role character varying(20) DEFAULT 'gallery'::character varying NOT NULL,
    sort_order smallint DEFAULT '0'::smallint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT recipe_media_role_check CHECK (((role)::text = ANY ((ARRAY['cover'::character varying, 'gallery'::character varying])::text[]))),
    CONSTRAINT recipe_media_sort_order_nonnegative_check CHECK ((sort_order >= 0))
);


--
-- Name: recipe_rating_replies; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_rating_replies (
    id bigint NOT NULL,
    recipe_rating_id bigint NOT NULL,
    user_id bigint NOT NULL,
    reply_text text NOT NULL,
    status character varying(20) DEFAULT 'published'::character varying NOT NULL,
    moderation_reason text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT recipe_rating_replies_rejected_reason_check CHECK ((((status)::text <> 'rejected'::text) OR ((moderation_reason IS NOT NULL) AND (btrim(moderation_reason) <> ''::text)))),
    CONSTRAINT recipe_rating_replies_status_check CHECK (((status)::text = ANY ((ARRAY['published'::character varying, 'pending'::character varying, 'rejected'::character varying])::text[])))
);


--
-- Name: recipe_rating_replies_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_rating_replies_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_rating_replies_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_rating_replies_id_seq OWNED BY public.recipe_rating_replies.id;


--
-- Name: recipe_rating_reports; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_rating_reports (
    id bigint NOT NULL,
    recipe_rating_id bigint NOT NULL,
    reporter_id bigint NOT NULL,
    reason text NOT NULL,
    status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT recipe_rating_reports_status_check CHECK (((status)::text = ANY ((ARRAY['pending'::character varying, 'dismissed'::character varying, 'upheld'::character varying])::text[])))
);


--
-- Name: recipe_rating_reports_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_rating_reports_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_rating_reports_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_rating_reports_id_seq OWNED BY public.recipe_rating_reports.id;


--
-- Name: recipe_ratings; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_ratings (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    user_id bigint NOT NULL,
    rating smallint NOT NULL,
    review_text text,
    review_status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    rating_status character varying(20) DEFAULT 'active'::character varying NOT NULL,
    moderation_reason text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    cooking_record_id bigint,
    CONSTRAINT recipe_ratings_rating_status_check CHECK (((rating_status)::text = ANY ((ARRAY['active'::character varying, 'removed'::character varying])::text[]))),
    CONSTRAINT recipe_ratings_removed_reason_check CHECK ((((rating_status)::text <> 'removed'::text) OR ((moderation_reason IS NOT NULL) AND (btrim(moderation_reason) <> ''::text)))),
    CONSTRAINT recipe_ratings_review_status_check CHECK (((review_status)::text = ANY ((ARRAY['pending'::character varying, 'published'::character varying, 'rejected'::character varying])::text[]))),
    CONSTRAINT recipe_ratings_value_check CHECK (((rating >= 1) AND (rating <= 5)))
);


--
-- Name: recipe_ratings_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_ratings_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_ratings_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_ratings_id_seq OWNED BY public.recipe_ratings.id;


--
-- Name: recipe_reuse_permissions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_reuse_permissions (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    recipe_revision_id bigint NOT NULL,
    supersedes_id bigint,
    mode character varying(40) DEFAULT 'none'::character varying NOT NULL,
    rights_basis character varying(50) NOT NULL,
    permission_reference text,
    evidence_path text,
    evidence_sha256 character(64),
    license_identifier character varying(255),
    license_url text,
    license_conditions jsonb DEFAULT '{}'::jsonb NOT NULL,
    allows_text_reproduction boolean DEFAULT false NOT NULL,
    allows_private_adaptation boolean DEFAULT false NOT NULL,
    allows_public_adaptation boolean DEFAULT false NOT NULL,
    allows_sharing boolean DEFAULT false NOT NULL,
    allows_commercial_use boolean DEFAULT false NOT NULL,
    allows_public_attribution boolean DEFAULT false NOT NULL,
    requires_attribution boolean DEFAULT false NOT NULL,
    requires_share_alike boolean DEFAULT false NOT NULL,
    prohibits_derivatives boolean DEFAULT false NOT NULL,
    verification_status character varying(20) DEFAULT 'pending'::character varying NOT NULL,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    review_notes text,
    created_by bigint NOT NULL,
    suspended_at timestamp(0) without time zone,
    suspended_by bigint,
    suspension_reason text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT reuse_adaptation_check CHECK ((((mode)::text = 'none'::text) OR (((verification_status)::text = 'verified'::text) AND allows_text_reproduction AND allows_private_adaptation AND (NOT prohibits_derivatives)))),
    CONSTRAINT reuse_basis_check CHECK ((length(btrim((rights_basis)::text)) > 0)),
    CONSTRAINT reuse_conditions_check CHECK ((jsonb_typeof(license_conditions) = 'object'::text)),
    CONSTRAINT reuse_evidence_check CHECK ((((evidence_path IS NULL) AND (evidence_sha256 IS NULL)) OR ((evidence_path IS NOT NULL) AND (evidence_sha256 IS NOT NULL) AND (length(btrim(evidence_path)) > 0) AND (evidence_sha256 ~ '^[a-f0-9]{64}$'::text) AND (evidence_path !~ '(^/|(^|/)\.\.(/|$)|://)'::text)))),
    CONSTRAINT reuse_mode_check CHECK (((mode)::text = ANY ((ARRAY['none'::character varying, 'personal'::character varying, 'personal_and_public_submission'::character varying])::text[]))),
    CONSTRAINT reuse_public_adaptation_check CHECK ((((mode)::text <> 'personal_and_public_submission'::text) OR (allows_public_adaptation AND ((NOT requires_attribution) OR allows_public_attribution)))),
    CONSTRAINT reuse_review_check CHECK ((((verification_status)::text = 'pending'::text) OR ((reviewed_by IS NOT NULL) AND (reviewed_at IS NOT NULL) AND (COALESCE(length(btrim(review_notes)), 0) > 0)))),
    CONSTRAINT reuse_suspension_check CHECK ((((suspended_at IS NULL) AND (suspended_by IS NULL) AND (suspension_reason IS NULL)) OR ((suspended_at IS NOT NULL) AND (suspended_by IS NOT NULL) AND (COALESCE(length(btrim(suspension_reason)), 0) > 0)))),
    CONSTRAINT reuse_verification_check CHECK (((verification_status)::text = ANY ((ARRAY['pending'::character varying, 'verified'::character varying, 'rejected'::character varying])::text[]))),
    CONSTRAINT reuse_verified_evidence_check CHECK ((((verification_status)::text <> 'verified'::text) OR ((COALESCE(length(btrim(permission_reference)), 0) > 0) OR (evidence_path IS NOT NULL))))
);


--
-- Name: recipe_reuse_permissions_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_reuse_permissions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_reuse_permissions_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_reuse_permissions_id_seq OWNED BY public.recipe_reuse_permissions.id;


--
-- Name: recipe_revision_audits; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_revision_audits (
    id bigint NOT NULL,
    recipe_revision_id bigint,
    recipe_id bigint NOT NULL,
    actor_id bigint,
    action character varying(40) NOT NULL,
    from_status character varying(20),
    to_status character varying(20),
    note text,
    metadata jsonb,
    created_at timestamp(0) without time zone DEFAULT CURRENT_TIMESTAMP NOT NULL
);


--
-- Name: recipe_revision_audits_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_revision_audits_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_revision_audits_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_revision_audits_id_seq OWNED BY public.recipe_revision_audits.id;


--
-- Name: recipe_revision_dependencies; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_revision_dependencies (
    id bigint NOT NULL,
    recipe_revision_id bigint NOT NULL,
    line_uuid uuid NOT NULL,
    component_recipe_id bigint NOT NULL,
    component_recipe_revision_id bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: recipe_revision_dependencies_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_revision_dependencies_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_revision_dependencies_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_revision_dependencies_id_seq OWNED BY public.recipe_revision_dependencies.id;


--
-- Name: recipe_revision_media; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_revision_media (
    id bigint NOT NULL,
    recipe_revision_id bigint NOT NULL,
    media_id bigint NOT NULL,
    usage character varying(20) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: recipe_revision_media_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_revision_media_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_revision_media_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_revision_media_id_seq OWNED BY public.recipe_revision_media.id;


--
-- Name: recipe_revision_settings; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_revision_settings (
    key character varying(50) NOT NULL,
    value character varying(50) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: recipe_revisions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_revisions (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    revision_number integer NOT NULL,
    status character varying(20) DEFAULT 'draft'::character varying NOT NULL,
    payload jsonb NOT NULL,
    resolved_ids jsonb,
    schema_version smallint DEFAULT '1'::smallint NOT NULL,
    content_hash character(64) NOT NULL,
    base_revision_id bigint,
    restored_from_revision_id bigint,
    created_by bigint,
    submitted_by bigint,
    submitted_at timestamp(0) without time zone,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    review_notes text,
    rejection_reason text,
    published_by bigint,
    published_at timestamp(0) without time zone,
    superseded_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    media_snapshot jsonb,
    media_snapshot_hash character varying(64),
    publication_context jsonb,
    publication_context_hash character(64),
    CONSTRAINT recipe_revisions_status_check CHECK (((status)::text = ANY ((ARRAY['draft'::character varying, 'in_review'::character varying, 'rejected'::character varying, 'published'::character varying, 'superseded'::character varying, 'retained'::character varying])::text[]))),
    CONSTRAINT revision_publication_context_check CHECK ((((publication_context IS NULL) AND (publication_context_hash IS NULL)) OR ((publication_context IS NOT NULL) AND (jsonb_typeof(publication_context) = 'object'::text) AND (publication_context_hash IS NOT NULL) AND (publication_context_hash ~ '^[a-f0-9]{64}$'::text))))
);


--
-- Name: recipe_revisions_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_revisions_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_revisions_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_revisions_id_seq OWNED BY public.recipe_revisions.id;


--
-- Name: recipe_shares; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_shares (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    user_id bigint NOT NULL,
    shared_by bigint,
    revoked_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    permission character varying(20) DEFAULT 'view'::character varying NOT NULL,
    CONSTRAINT recipe_shares_permission_check CHECK (((permission)::text = 'view'::text))
);


--
-- Name: recipe_shares_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_shares_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_shares_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_shares_id_seq OWNED BY public.recipe_shares.id;


--
-- Name: recipe_step_group_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_step_group_translations (
    id bigint NOT NULL,
    recipe_step_group_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    title character varying(150) NOT NULL,
    description text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT recipe_step_group_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: recipe_step_group_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_step_group_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_step_group_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_step_group_translations_id_seq OWNED BY public.recipe_step_group_translations.id;


--
-- Name: recipe_step_groups; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_step_groups (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    "position" integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT recipe_step_groups_position_check CHECK (("position" >= 0))
);


--
-- Name: recipe_step_groups_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_step_groups_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_step_groups_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_step_groups_id_seq OWNED BY public.recipe_step_groups.id;


--
-- Name: recipe_step_media; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_step_media (
    recipe_step_id bigint NOT NULL,
    media_id bigint NOT NULL,
    sort_order smallint DEFAULT '0'::smallint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    kind character varying(20) DEFAULT 'image'::character varying NOT NULL,
    CONSTRAINT recipe_step_media_kind_check CHECK (((kind)::text = ANY ((ARRAY['image'::character varying, 'video'::character varying])::text[]))),
    CONSTRAINT recipe_step_media_sort_order_nonnegative_check CHECK ((sort_order >= 0))
);


--
-- Name: recipe_step_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_step_translations (
    id bigint NOT NULL,
    recipe_step_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    instruction text NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT recipe_step_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: recipe_step_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_step_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_step_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_step_translations_id_seq OWNED BY public.recipe_step_translations.id;


--
-- Name: recipe_steps; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_steps (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    step_number smallint NOT NULL,
    duration_minutes smallint,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    recipe_step_group_id bigint,
    CONSTRAINT recipe_steps_duration_positive_check CHECK (((duration_minutes IS NULL) OR (duration_minutes > 0))),
    CONSTRAINT recipe_steps_step_number_positive_check CHECK ((step_number > 0))
);


--
-- Name: recipe_steps_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_steps_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_steps_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_steps_id_seq OWNED BY public.recipe_steps.id;


--
-- Name: recipe_tag; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_tag (
    recipe_id bigint NOT NULL,
    tag_id bigint NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: recipe_tip_links; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_tip_links (
    recipe_tip_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    recipe_revision_id bigint
);


--
-- Name: recipe_tip_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_tip_translations (
    id bigint NOT NULL,
    recipe_tip_id bigint NOT NULL,
    locale character varying(2) NOT NULL,
    heading character varying(255) DEFAULT ''::character varying NOT NULL,
    body text,
    CONSTRAINT recipe_tip_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: recipe_tip_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_tip_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_tip_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_tip_translations_id_seq OWNED BY public.recipe_tip_translations.id;


--
-- Name: recipe_tips; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_tips (
    id bigint NOT NULL,
    author_id bigint,
    approved_by bigint,
    type character varying(24) NOT NULL,
    status character varying(20) DEFAULT 'draft'::character varying NOT NULL,
    printable boolean DEFAULT false NOT NULL,
    published_at timestamp(0) with time zone,
    edit_version integer DEFAULT 1 NOT NULL,
    created_at timestamp(0) with time zone,
    updated_at timestamp(0) with time zone
);


--
-- Name: recipe_tips_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_tips_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_tips_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_tips_id_seq OWNED BY public.recipe_tips.id;


--
-- Name: recipe_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_translations (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    title character varying(255) NOT NULL,
    slug character varying(255) NOT NULL,
    summary text,
    introduction text,
    seo_title character varying(255),
    seo_description character varying(320),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT recipe_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[]))),
    CONSTRAINT recipe_translations_slug_format_check CHECK ((((slug)::text = lower((slug)::text)) AND ((slug)::text ~ '^[^\s/?#]+$'::text)))
);


--
-- Name: recipe_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_translations_id_seq OWNED BY public.recipe_translations.id;


--
-- Name: recipe_yields; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipe_yields (
    id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    basis character varying(20) NOT NULL,
    quantity numeric(12,4) NOT NULL,
    unit_id bigint NOT NULL,
    evidence jsonb NOT NULL,
    verified_by bigint NOT NULL,
    verified_at timestamp(0) without time zone NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT recipe_yields_basis_check CHECK (((basis)::text = ANY ((ARRAY['weight'::character varying, 'volume'::character varying])::text[]))),
    CONSTRAINT recipe_yields_evidence_check CHECK (((jsonb_typeof(evidence) = 'object'::text) AND (evidence <> '{}'::jsonb))),
    CONSTRAINT recipe_yields_quantity_check CHECK ((quantity > (0)::numeric))
);


--
-- Name: recipe_yields_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipe_yields_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipe_yields_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipe_yields_id_seq OWNED BY public.recipe_yields.id;


--
-- Name: recipes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.recipes (
    id bigint NOT NULL,
    author_id bigint NOT NULL,
    status character varying(20) DEFAULT 'draft'::character varying NOT NULL,
    difficulty character varying(20),
    prep_minutes smallint DEFAULT '0'::smallint NOT NULL,
    cook_minutes smallint DEFAULT '0'::smallint NOT NULL,
    rest_minutes smallint DEFAULT '0'::smallint NOT NULL,
    base_servings numeric(8,2) DEFAULT '2'::numeric NOT NULL,
    is_featured boolean DEFAULT false NOT NULL,
    published_at timestamp(0) without time zone,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    deleted_at timestamp(0) without time zone,
    visibility character varying(20) DEFAULT 'private'::character varying NOT NULL,
    submitted_at timestamp(0) without time zone,
    reviewed_by bigint,
    reviewed_at timestamp(0) without time zone,
    rejection_reason text,
    current_revision_id bigint,
    derived_from_recipe_id bigint,
    CONSTRAINT recipes_base_servings_positive_check CHECK ((base_servings > (0)::numeric)),
    CONSTRAINT recipes_no_self_derivation CHECK (((derived_from_recipe_id IS NULL) OR (derived_from_recipe_id <> id))),
    CONSTRAINT recipes_public_requires_published_check CHECK ((((visibility)::text <> 'public'::text) OR ((status)::text = 'published'::text))),
    CONSTRAINT recipes_published_at_required_check CHECK ((((status)::text <> 'published'::text) OR (published_at IS NOT NULL))),
    CONSTRAINT recipes_status_check CHECK (((status)::text = ANY ((ARRAY['draft'::character varying, 'pending'::character varying, 'published'::character varying, 'archived'::character varying])::text[]))),
    CONSTRAINT recipes_status_valid_check CHECK (((status)::text = ANY ((ARRAY['draft'::character varying, 'pending'::character varying, 'published'::character varying, 'archived'::character varying])::text[]))),
    CONSTRAINT recipes_visibility_check CHECK (((visibility)::text = ANY ((ARRAY['private'::character varying, 'shared'::character varying, 'public'::character varying])::text[])))
);


--
-- Name: recipes_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.recipes_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: recipes_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.recipes_id_seq OWNED BY public.recipes.id;


--
-- Name: role_has_permissions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.role_has_permissions (
    permission_id bigint NOT NULL,
    role_id bigint NOT NULL
);


--
-- Name: roles; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.roles (
    id bigint NOT NULL,
    name character varying(255) NOT NULL,
    guard_name character varying(255) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: roles_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.roles_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: roles_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.roles_id_seq OWNED BY public.roles.id;


--
-- Name: scaling_mode_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.scaling_mode_translations (
    id bigint NOT NULL,
    scaling_mode_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    name character varying(100) NOT NULL,
    description text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT scaling_mode_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: scaling_mode_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.scaling_mode_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: scaling_mode_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.scaling_mode_translations_id_seq OWNED BY public.scaling_mode_translations.id;


--
-- Name: scaling_modes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.scaling_modes (
    id bigint NOT NULL,
    code character varying(20) NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: scaling_modes_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.scaling_modes_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: scaling_modes_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.scaling_modes_id_seq OWNED BY public.scaling_modes.id;


--
-- Name: sessions; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.sessions (
    id character varying(255) NOT NULL,
    user_id bigint,
    ip_address character varying(45),
    user_agent text,
    payload text NOT NULL,
    last_activity integer NOT NULL
);


--
-- Name: shopping_list_items; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.shopping_list_items (
    id bigint NOT NULL,
    shopping_list_id bigint NOT NULL,
    ingredient_id bigint,
    custom_name character varying(120),
    unit_id bigint,
    generated_key character varying(80),
    is_manual boolean DEFAULT false NOT NULL,
    is_optional boolean DEFAULT false NOT NULL,
    is_stale boolean DEFAULT false NOT NULL,
    quantity numeric(14,4),
    checked_at timestamp(0) without time zone,
    checked_by bigint,
    checked_base_quantity numeric(18,4),
    extra_quantity numeric(14,4),
    version integer DEFAULT 1 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    source_requirements jsonb DEFAULT '[]'::jsonb NOT NULL,
    CONSTRAINT shopping_list_items_origin_check CHECK (((is_manual AND (generated_key IS NULL)) OR ((NOT is_manual) AND (generated_key IS NOT NULL) AND (ingredient_id IS NOT NULL)))),
    CONSTRAINT shopping_list_items_quantity_check CHECK (((quantity IS NULL) OR (quantity >= (0)::numeric))),
    CONSTRAINT shopping_list_items_subject_check CHECK (((ingredient_id IS NOT NULL) OR (custom_name IS NOT NULL))),
    CONSTRAINT shopping_source_requirements_array CHECK ((jsonb_typeof(source_requirements) = 'array'::text))
);


--
-- Name: shopping_list_items_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.shopping_list_items_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: shopping_list_items_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.shopping_list_items_id_seq OWNED BY public.shopping_list_items.id;


--
-- Name: shopping_lists; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.shopping_lists (
    id bigint NOT NULL,
    meal_plan_id bigint NOT NULL,
    last_generated_at timestamp(0) without time zone,
    version integer DEFAULT 1 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: shopping_lists_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.shopping_lists_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: shopping_lists_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.shopping_lists_id_seq OWNED BY public.shopping_lists.id;


--
-- Name: tag_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.tag_translations (
    id bigint NOT NULL,
    tag_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    name character varying(150) NOT NULL,
    slug character varying(180) NOT NULL,
    description text,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT tag_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[]))),
    CONSTRAINT tag_translations_slug_format_check CHECK ((((slug)::text = lower((slug)::text)) AND ((slug)::text ~ '^[^\s/?#]+$'::text)))
);


--
-- Name: tag_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.tag_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: tag_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.tag_translations_id_seq OWNED BY public.tag_translations.id;


--
-- Name: tags; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.tags (
    id bigint NOT NULL,
    code character varying(100) NOT NULL,
    is_active boolean DEFAULT true NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    classification character varying(30) DEFAULT 'unclassified'::character varying NOT NULL,
    is_public_enabled boolean DEFAULT false NOT NULL,
    group_code character varying(30),
    CONSTRAINT tags_classification_check CHECK (((classification)::text = ANY ((ARRAY['unclassified'::character varying, 'descriptive'::character varying, 'cuisine'::character varying, 'diet_style'::character varying, 'nutrition_claim'::character varying, 'ingredient_allergen'::character varying])::text[])))
);


--
-- Name: tags_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.tags_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: tags_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.tags_id_seq OWNED BY public.tags.id;


--
-- Name: unit_translations; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.unit_translations (
    id bigint NOT NULL,
    unit_id bigint NOT NULL,
    locale character varying(5) NOT NULL,
    name character varying(100) NOT NULL,
    abbreviation character varying(30) NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT unit_translations_locale_check CHECK (((locale)::text = ANY ((ARRAY['en'::character varying, 'el'::character varying])::text[])))
);


--
-- Name: unit_translations_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.unit_translations_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: unit_translations_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.unit_translations_id_seq OWNED BY public.unit_translations.id;


--
-- Name: units; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.units (
    id bigint NOT NULL,
    code character varying(30) NOT NULL,
    unit_type character varying(20) NOT NULL,
    base_conversion numeric(18,8),
    allow_fraction boolean DEFAULT true NOT NULL,
    is_scalable boolean DEFAULT true NOT NULL,
    sort_order integer DEFAULT 0 NOT NULL,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT units_base_conversion_positive_check CHECK (((base_conversion IS NULL) OR (base_conversion > (0)::numeric))),
    CONSTRAINT units_unit_type_check CHECK (((unit_type)::text = ANY ((ARRAY['mass'::character varying, 'volume'::character varying, 'count'::character varying])::text[])))
);


--
-- Name: units_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.units_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: units_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.units_id_seq OWNED BY public.units.id;


--
-- Name: user_entitlements; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.user_entitlements (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    plan_id bigint NOT NULL,
    personal_recipe_limit_override integer,
    sharing_limit_override integer,
    granted_by bigint,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    CONSTRAINT user_entitlements_recipe_override_check CHECK (((personal_recipe_limit_override IS NULL) OR (personal_recipe_limit_override >= 0))),
    CONSTRAINT user_entitlements_sharing_override_check CHECK (((sharing_limit_override IS NULL) OR (sharing_limit_override >= 0)))
);


--
-- Name: user_entitlements_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.user_entitlements_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: user_entitlements_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.user_entitlements_id_seq OWNED BY public.user_entitlements.id;


--
-- Name: user_recipe_ingredient_changes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.user_recipe_ingredient_changes (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    recipe_ingredient_id bigint NOT NULL,
    alternative_ingredient_id bigint NOT NULL,
    note character varying(500),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone,
    source_recipe_revision_id bigint
);


--
-- Name: user_recipe_ingredient_changes_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.user_recipe_ingredient_changes_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: user_recipe_ingredient_changes_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.user_recipe_ingredient_changes_id_seq OWNED BY public.user_recipe_ingredient_changes.id;


--
-- Name: user_recipe_notes; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.user_recipe_notes (
    id bigint NOT NULL,
    user_id bigint NOT NULL,
    recipe_id bigint NOT NULL,
    body text NOT NULL,
    last_cooked_on date,
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: user_recipe_notes_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.user_recipe_notes_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: user_recipe_notes_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.user_recipe_notes_id_seq OWNED BY public.user_recipe_notes.id;


--
-- Name: users; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.users (
    id bigint NOT NULL,
    name character varying(255) NOT NULL,
    email character varying(255) NOT NULL,
    email_verified_at timestamp(0) without time zone,
    password character varying(255) NOT NULL,
    remember_token character varying(100),
    created_at timestamp(0) without time zone,
    updated_at timestamp(0) without time zone
);


--
-- Name: users_id_seq; Type: SEQUENCE; Schema: public; Owner: -
--

CREATE SEQUENCE public.users_id_seq
    START WITH 1
    INCREMENT BY 1
    NO MINVALUE
    NO MAXVALUE
    CACHE 1;


--
-- Name: users_id_seq; Type: SEQUENCE OWNED BY; Schema: public; Owner: -
--

ALTER SEQUENCE public.users_id_seq OWNED BY public.users.id;


--
-- Name: analytics_daily_metrics id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.analytics_daily_metrics ALTER COLUMN id SET DEFAULT nextval('public.analytics_daily_metrics_id_seq'::regclass);


--
-- Name: analytics_events id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.analytics_events ALTER COLUMN id SET DEFAULT nextval('public.analytics_events_id_seq'::regclass);


--
-- Name: archived_meal_plan_entry_substitutions id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.archived_meal_plan_entry_substitutions ALTER COLUMN id SET DEFAULT nextval('public.archived_meal_plan_entry_substitutions_id_seq'::regclass);


--
-- Name: archived_personal_ingredient_changes id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.archived_personal_ingredient_changes ALTER COLUMN id SET DEFAULT nextval('public.archived_personal_ingredient_changes_id_seq'::regclass);


--
-- Name: batch_cook_movements id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cook_movements ALTER COLUMN id SET DEFAULT nextval('public.batch_cook_movements_id_seq'::regclass);


--
-- Name: batch_cooks id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cooks ALTER COLUMN id SET DEFAULT nextval('public.batch_cooks_id_seq'::regclass);


--
-- Name: categories id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.categories ALTER COLUMN id SET DEFAULT nextval('public.categories_id_seq'::regclass);


--
-- Name: category_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.category_translations ALTER COLUMN id SET DEFAULT nextval('public.category_translations_id_seq'::regclass);


--
-- Name: contributor_requests id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.contributor_requests ALTER COLUMN id SET DEFAULT nextval('public.contributor_requests_id_seq'::regclass);


--
-- Name: cooking_record_photos id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cooking_record_photos ALTER COLUMN id SET DEFAULT nextval('public.cooking_record_photos_id_seq'::regclass);


--
-- Name: dietary_claim_audits id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.dietary_claim_audits ALTER COLUMN id SET DEFAULT nextval('public.dietary_claim_audits_id_seq'::regclass);


--
-- Name: difficulties id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.difficulties ALTER COLUMN id SET DEFAULT nextval('public.difficulties_id_seq'::regclass);


--
-- Name: difficulty_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.difficulty_translations ALTER COLUMN id SET DEFAULT nextval('public.difficulty_translations_id_seq'::regclass);


--
-- Name: editorial_article_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_article_translations ALTER COLUMN id SET DEFAULT nextval('public.editorial_article_translations_id_seq'::regclass);


--
-- Name: editorial_article_versions id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_article_versions ALTER COLUMN id SET DEFAULT nextval('public.editorial_article_versions_id_seq'::regclass);


--
-- Name: editorial_articles id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_articles ALTER COLUMN id SET DEFAULT nextval('public.editorial_articles_id_seq'::regclass);


--
-- Name: failed_jobs id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs ALTER COLUMN id SET DEFAULT nextval('public.failed_jobs_id_seq'::regclass);


--
-- Name: household_invitations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.household_invitations ALTER COLUMN id SET DEFAULT nextval('public.household_invitations_id_seq'::regclass);


--
-- Name: household_members id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.household_members ALTER COLUMN id SET DEFAULT nextval('public.household_members_id_seq'::regclass);


--
-- Name: households id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.households ALTER COLUMN id SET DEFAULT nextval('public.households_id_seq'::regclass);


--
-- Name: ingredient_aliases id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_aliases ALTER COLUMN id SET DEFAULT nextval('public.ingredient_aliases_id_seq'::regclass);


--
-- Name: ingredient_allergen_assessments id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_allergen_assessments ALTER COLUMN id SET DEFAULT nextval('public.ingredient_allergen_assessments_id_seq'::regclass);


--
-- Name: ingredient_catalog_group_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_catalog_group_translations ALTER COLUMN id SET DEFAULT nextval('public.ingredient_catalog_group_translations_id_seq'::regclass);


--
-- Name: ingredient_catalog_groups id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_catalog_groups ALTER COLUMN id SET DEFAULT nextval('public.ingredient_catalog_groups_id_seq'::regclass);


--
-- Name: ingredient_components id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_components ALTER COLUMN id SET DEFAULT nextval('public.ingredient_components_id_seq'::regclass);


--
-- Name: ingredient_dietary_assessments id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_dietary_assessments ALTER COLUMN id SET DEFAULT nextval('public.ingredient_dietary_assessments_id_seq'::regclass);


--
-- Name: ingredient_dietary_profiles id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_dietary_profiles ALTER COLUMN id SET DEFAULT nextval('public.ingredient_dietary_profiles_id_seq'::regclass);


--
-- Name: ingredient_group_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_group_translations ALTER COLUMN id SET DEFAULT nextval('public.ingredient_group_translations_id_seq'::regclass);


--
-- Name: ingredient_groups id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_groups ALTER COLUMN id SET DEFAULT nextval('public.ingredient_groups_id_seq'::regclass);


--
-- Name: ingredient_media id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_media ALTER COLUMN id SET DEFAULT nextval('public.ingredient_media_id_seq'::regclass);


--
-- Name: ingredient_substitution_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_substitution_translations ALTER COLUMN id SET DEFAULT nextval('public.ingredient_substitution_translations_id_seq'::regclass);


--
-- Name: ingredient_substitutions id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_substitutions ALTER COLUMN id SET DEFAULT nextval('public.ingredient_substitutions_id_seq'::regclass);


--
-- Name: ingredient_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_translations ALTER COLUMN id SET DEFAULT nextval('public.ingredient_translations_id_seq'::regclass);


--
-- Name: ingredients id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredients ALTER COLUMN id SET DEFAULT nextval('public.ingredients_id_seq'::regclass);


--
-- Name: jobs id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.jobs ALTER COLUMN id SET DEFAULT nextval('public.jobs_id_seq'::regclass);


--
-- Name: meal_plan_entries id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entries ALTER COLUMN id SET DEFAULT nextval('public.meal_plan_entries_id_seq'::regclass);


--
-- Name: meal_plan_entry_component_modes id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_component_modes ALTER COLUMN id SET DEFAULT nextval('public.meal_plan_entry_component_modes_id_seq'::regclass);


--
-- Name: meal_plan_entry_substitutions id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_substitutions ALTER COLUMN id SET DEFAULT nextval('public.meal_plan_entry_substitutions_id_seq'::regclass);


--
-- Name: meal_plan_shares id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_shares ALTER COLUMN id SET DEFAULT nextval('public.meal_plan_shares_id_seq'::regclass);


--
-- Name: meal_plan_template_entries id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_template_entries ALTER COLUMN id SET DEFAULT nextval('public.meal_plan_template_entries_id_seq'::regclass);


--
-- Name: meal_plan_templates id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_templates ALTER COLUMN id SET DEFAULT nextval('public.meal_plan_templates_id_seq'::regclass);


--
-- Name: meal_plans id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plans ALTER COLUMN id SET DEFAULT nextval('public.meal_plans_id_seq'::regclass);


--
-- Name: media id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.media ALTER COLUMN id SET DEFAULT nextval('public.media_id_seq'::regclass);


--
-- Name: media_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.media_translations ALTER COLUMN id SET DEFAULT nextval('public.media_translations_id_seq'::regclass);


--
-- Name: migrations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.migrations ALTER COLUMN id SET DEFAULT nextval('public.migrations_id_seq'::regclass);


--
-- Name: newsletter_campaign_items id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaign_items ALTER COLUMN id SET DEFAULT nextval('public.newsletter_campaign_items_id_seq'::regclass);


--
-- Name: newsletter_campaigns id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaigns ALTER COLUMN id SET DEFAULT nextval('public.newsletter_campaigns_id_seq'::regclass);


--
-- Name: newsletter_consent_tokens id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_consent_tokens ALTER COLUMN id SET DEFAULT nextval('public.newsletter_consent_tokens_id_seq'::regclass);


--
-- Name: newsletter_deliveries id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_deliveries ALTER COLUMN id SET DEFAULT nextval('public.newsletter_deliveries_id_seq'::regclass);


--
-- Name: newsletter_subscribers id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_subscribers ALTER COLUMN id SET DEFAULT nextval('public.newsletter_subscribers_id_seq'::regclass);


--
-- Name: permissions id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.permissions ALTER COLUMN id SET DEFAULT nextval('public.permissions_id_seq'::regclass);


--
-- Name: plans id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.plans ALTER COLUMN id SET DEFAULT nextval('public.plans_id_seq'::regclass);


--
-- Name: recipe_cooking_records id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_cooking_records ALTER COLUMN id SET DEFAULT nextval('public.recipe_cooking_records_id_seq'::regclass);


--
-- Name: recipe_derivation_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivation_translations ALTER COLUMN id SET DEFAULT nextval('public.recipe_derivation_translations_id_seq'::regclass);


--
-- Name: recipe_derivations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivations ALTER COLUMN id SET DEFAULT nextval('public.recipe_derivations_id_seq'::regclass);


--
-- Name: recipe_dietary_claims id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_dietary_claims ALTER COLUMN id SET DEFAULT nextval('public.recipe_dietary_claims_id_seq'::regclass);


--
-- Name: recipe_ingredient_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredient_translations ALTER COLUMN id SET DEFAULT nextval('public.recipe_ingredient_translations_id_seq'::regclass);


--
-- Name: recipe_ingredients id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients ALTER COLUMN id SET DEFAULT nextval('public.recipe_ingredients_id_seq'::regclass);


--
-- Name: recipe_rating_replies id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_rating_replies ALTER COLUMN id SET DEFAULT nextval('public.recipe_rating_replies_id_seq'::regclass);


--
-- Name: recipe_rating_reports id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_rating_reports ALTER COLUMN id SET DEFAULT nextval('public.recipe_rating_reports_id_seq'::regclass);


--
-- Name: recipe_ratings id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ratings ALTER COLUMN id SET DEFAULT nextval('public.recipe_ratings_id_seq'::regclass);


--
-- Name: recipe_reuse_permissions id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_reuse_permissions ALTER COLUMN id SET DEFAULT nextval('public.recipe_reuse_permissions_id_seq'::regclass);


--
-- Name: recipe_revision_audits id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_audits ALTER COLUMN id SET DEFAULT nextval('public.recipe_revision_audits_id_seq'::regclass);


--
-- Name: recipe_revision_dependencies id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_dependencies ALTER COLUMN id SET DEFAULT nextval('public.recipe_revision_dependencies_id_seq'::regclass);


--
-- Name: recipe_revision_media id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_media ALTER COLUMN id SET DEFAULT nextval('public.recipe_revision_media_id_seq'::regclass);


--
-- Name: recipe_revisions id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revisions ALTER COLUMN id SET DEFAULT nextval('public.recipe_revisions_id_seq'::regclass);


--
-- Name: recipe_shares id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_shares ALTER COLUMN id SET DEFAULT nextval('public.recipe_shares_id_seq'::regclass);


--
-- Name: recipe_step_group_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_group_translations ALTER COLUMN id SET DEFAULT nextval('public.recipe_step_group_translations_id_seq'::regclass);


--
-- Name: recipe_step_groups id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_groups ALTER COLUMN id SET DEFAULT nextval('public.recipe_step_groups_id_seq'::regclass);


--
-- Name: recipe_step_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_translations ALTER COLUMN id SET DEFAULT nextval('public.recipe_step_translations_id_seq'::regclass);


--
-- Name: recipe_steps id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_steps ALTER COLUMN id SET DEFAULT nextval('public.recipe_steps_id_seq'::regclass);


--
-- Name: recipe_tip_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tip_translations ALTER COLUMN id SET DEFAULT nextval('public.recipe_tip_translations_id_seq'::regclass);


--
-- Name: recipe_tips id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tips ALTER COLUMN id SET DEFAULT nextval('public.recipe_tips_id_seq'::regclass);


--
-- Name: recipe_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_translations ALTER COLUMN id SET DEFAULT nextval('public.recipe_translations_id_seq'::regclass);


--
-- Name: recipe_yields id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_yields ALTER COLUMN id SET DEFAULT nextval('public.recipe_yields_id_seq'::regclass);


--
-- Name: recipes id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipes ALTER COLUMN id SET DEFAULT nextval('public.recipes_id_seq'::regclass);


--
-- Name: roles id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.roles ALTER COLUMN id SET DEFAULT nextval('public.roles_id_seq'::regclass);


--
-- Name: scaling_mode_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.scaling_mode_translations ALTER COLUMN id SET DEFAULT nextval('public.scaling_mode_translations_id_seq'::regclass);


--
-- Name: scaling_modes id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.scaling_modes ALTER COLUMN id SET DEFAULT nextval('public.scaling_modes_id_seq'::regclass);


--
-- Name: shopping_list_items id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.shopping_list_items ALTER COLUMN id SET DEFAULT nextval('public.shopping_list_items_id_seq'::regclass);


--
-- Name: shopping_lists id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.shopping_lists ALTER COLUMN id SET DEFAULT nextval('public.shopping_lists_id_seq'::regclass);


--
-- Name: tag_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tag_translations ALTER COLUMN id SET DEFAULT nextval('public.tag_translations_id_seq'::regclass);


--
-- Name: tags id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tags ALTER COLUMN id SET DEFAULT nextval('public.tags_id_seq'::regclass);


--
-- Name: unit_translations id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.unit_translations ALTER COLUMN id SET DEFAULT nextval('public.unit_translations_id_seq'::regclass);


--
-- Name: units id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.units ALTER COLUMN id SET DEFAULT nextval('public.units_id_seq'::regclass);


--
-- Name: user_entitlements id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_entitlements ALTER COLUMN id SET DEFAULT nextval('public.user_entitlements_id_seq'::regclass);


--
-- Name: user_recipe_ingredient_changes id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_ingredient_changes ALTER COLUMN id SET DEFAULT nextval('public.user_recipe_ingredient_changes_id_seq'::regclass);


--
-- Name: user_recipe_notes id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_notes ALTER COLUMN id SET DEFAULT nextval('public.user_recipe_notes_id_seq'::regclass);


--
-- Name: users id; Type: DEFAULT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.users ALTER COLUMN id SET DEFAULT nextval('public.users_id_seq'::regclass);


--
-- Name: analytics_daily_metrics analytics_daily_metrics_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.analytics_daily_metrics
    ADD CONSTRAINT analytics_daily_metrics_pkey PRIMARY KEY (id);


--
-- Name: analytics_daily_metrics analytics_dimensions_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.analytics_daily_metrics
    ADD CONSTRAINT analytics_dimensions_unique UNIQUE (metric_date, metric_code, subject_type, subject_id, method, locale);


--
-- Name: analytics_events analytics_events_dedup_key_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.analytics_events
    ADD CONSTRAINT analytics_events_dedup_key_unique UNIQUE (dedup_key);


--
-- Name: analytics_events analytics_events_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.analytics_events
    ADD CONSTRAINT analytics_events_pkey PRIMARY KEY (id);


--
-- Name: analytics_receipts analytics_receipts_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.analytics_receipts
    ADD CONSTRAINT analytics_receipts_pkey PRIMARY KEY (dedup_key);


--
-- Name: analytics_retention_state analytics_retention_state_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.analytics_retention_state
    ADD CONSTRAINT analytics_retention_state_pkey PRIMARY KEY (id);


--
-- Name: archived_meal_plan_entry_substitutions archived_meal_plan_entry_substitutions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.archived_meal_plan_entry_substitutions
    ADD CONSTRAINT archived_meal_plan_entry_substitutions_pkey PRIMARY KEY (id);


--
-- Name: archived_personal_ingredient_changes archived_personal_ingredient_changes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.archived_personal_ingredient_changes
    ADD CONSTRAINT archived_personal_ingredient_changes_pkey PRIMARY KEY (id);


--
-- Name: article_ingredient_links article_ingredient_links_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.article_ingredient_links
    ADD CONSTRAINT article_ingredient_links_pkey PRIMARY KEY (editorial_article_id, ingredient_id);


--
-- Name: article_recipe_links article_recipe_links_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.article_recipe_links
    ADD CONSTRAINT article_recipe_links_pkey PRIMARY KEY (editorial_article_id, recipe_id);


--
-- Name: article_tip_links article_tip_links_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.article_tip_links
    ADD CONSTRAINT article_tip_links_pkey PRIMARY KEY (editorial_article_id, recipe_tip_id);


--
-- Name: batch_cook_movements batch_cook_movements_batch_cook_id_idempotency_key_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cook_movements
    ADD CONSTRAINT batch_cook_movements_batch_cook_id_idempotency_key_unique UNIQUE (batch_cook_id, idempotency_key);


--
-- Name: batch_cook_movements batch_cook_movements_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cook_movements
    ADD CONSTRAINT batch_cook_movements_pkey PRIMARY KEY (id);


--
-- Name: batch_cooks batch_cooks_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cooks
    ADD CONSTRAINT batch_cooks_pkey PRIMARY KEY (id);


--
-- Name: cache_locks cache_locks_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cache_locks
    ADD CONSTRAINT cache_locks_pkey PRIMARY KEY (key);


--
-- Name: cache cache_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cache
    ADD CONSTRAINT cache_pkey PRIMARY KEY (key);


--
-- Name: categories categories_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.categories
    ADD CONSTRAINT categories_code_unique UNIQUE (code);


--
-- Name: categories categories_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.categories
    ADD CONSTRAINT categories_pkey PRIMARY KEY (id);


--
-- Name: category_translations category_translations_category_id_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.category_translations
    ADD CONSTRAINT category_translations_category_id_locale_unique UNIQUE (category_id, locale);


--
-- Name: category_translations category_translations_locale_slug_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.category_translations
    ADD CONSTRAINT category_translations_locale_slug_unique UNIQUE (locale, slug);


--
-- Name: category_translations category_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.category_translations
    ADD CONSTRAINT category_translations_pkey PRIMARY KEY (id);


--
-- Name: contributor_requests contributor_requests_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.contributor_requests
    ADD CONSTRAINT contributor_requests_pkey PRIMARY KEY (id);


--
-- Name: cooking_record_photos cooking_record_photos_cooking_record_id_media_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cooking_record_photos
    ADD CONSTRAINT cooking_record_photos_cooking_record_id_media_id_unique UNIQUE (cooking_record_id, media_id);


--
-- Name: cooking_record_photos cooking_record_photos_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cooking_record_photos
    ADD CONSTRAINT cooking_record_photos_pkey PRIMARY KEY (id);


--
-- Name: recipe_cooking_records cooking_records_session_unq; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_cooking_records
    ADD CONSTRAINT cooking_records_session_unq UNIQUE (cooking_session_id);


--
-- Name: cooking_sessions cooking_sessions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cooking_sessions
    ADD CONSTRAINT cooking_sessions_pkey PRIMARY KEY (id);


--
-- Name: cooking_sessions cooking_sessions_user_id_request_key_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cooking_sessions
    ADD CONSTRAINT cooking_sessions_user_id_request_key_unique UNIQUE (user_id, request_key);


--
-- Name: dietary_claim_audits dietary_claim_audits_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.dietary_claim_audits
    ADD CONSTRAINT dietary_claim_audits_pkey PRIMARY KEY (id);


--
-- Name: difficulties difficulties_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.difficulties
    ADD CONSTRAINT difficulties_code_unique UNIQUE (code);


--
-- Name: difficulties difficulties_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.difficulties
    ADD CONSTRAINT difficulties_pkey PRIMARY KEY (id);


--
-- Name: difficulty_translations difficulty_translations_difficulty_id_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.difficulty_translations
    ADD CONSTRAINT difficulty_translations_difficulty_id_locale_unique UNIQUE (difficulty_id, locale);


--
-- Name: difficulty_translations difficulty_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.difficulty_translations
    ADD CONSTRAINT difficulty_translations_pkey PRIMARY KEY (id);


--
-- Name: editorial_article_translations editorial_article_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_article_translations
    ADD CONSTRAINT editorial_article_locale_unique UNIQUE (editorial_article_id, locale);


--
-- Name: editorial_article_translations editorial_article_translations_locale_slug_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_article_translations
    ADD CONSTRAINT editorial_article_translations_locale_slug_unique UNIQUE (locale, slug);


--
-- Name: editorial_article_translations editorial_article_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_article_translations
    ADD CONSTRAINT editorial_article_translations_pkey PRIMARY KEY (id);


--
-- Name: editorial_article_versions editorial_article_version_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_article_versions
    ADD CONSTRAINT editorial_article_version_unique UNIQUE (editorial_article_id, edit_version);


--
-- Name: editorial_article_versions editorial_article_versions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_article_versions
    ADD CONSTRAINT editorial_article_versions_pkey PRIMARY KEY (id);


--
-- Name: editorial_articles editorial_articles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_articles
    ADD CONSTRAINT editorial_articles_pkey PRIMARY KEY (id);


--
-- Name: meal_plan_entry_component_modes entry_component_mode_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_component_modes
    ADD CONSTRAINT entry_component_mode_unique UNIQUE (meal_plan_entry_id, path);


--
-- Name: failed_jobs failed_jobs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs
    ADD CONSTRAINT failed_jobs_pkey PRIMARY KEY (id);


--
-- Name: failed_jobs failed_jobs_uuid_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.failed_jobs
    ADD CONSTRAINT failed_jobs_uuid_unique UNIQUE (uuid);


--
-- Name: household_invitations household_invitations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.household_invitations
    ADD CONSTRAINT household_invitations_pkey PRIMARY KEY (id);


--
-- Name: household_invitations household_invitations_token_hash_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.household_invitations
    ADD CONSTRAINT household_invitations_token_hash_unique UNIQUE (token_hash);


--
-- Name: household_members household_members_household_id_user_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.household_members
    ADD CONSTRAINT household_members_household_id_user_id_unique UNIQUE (household_id, user_id);


--
-- Name: household_members household_members_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.household_members
    ADD CONSTRAINT household_members_pkey PRIMARY KEY (id);


--
-- Name: households households_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.households
    ADD CONSTRAINT households_pkey PRIMARY KEY (id);


--
-- Name: ingredient_aliases ingredient_aliases_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_aliases
    ADD CONSTRAINT ingredient_aliases_pkey PRIMARY KEY (id);


--
-- Name: ingredient_allergen_assessments ingredient_allergen_assessments_ingredient_id_allergen_code_uni; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_allergen_assessments
    ADD CONSTRAINT ingredient_allergen_assessments_ingredient_id_allergen_code_uni UNIQUE (ingredient_id, allergen_code);


--
-- Name: ingredient_allergen_assessments ingredient_allergen_assessments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_allergen_assessments
    ADD CONSTRAINT ingredient_allergen_assessments_pkey PRIMARY KEY (id);


--
-- Name: ingredient_catalog_group_translations ingredient_catalog_group_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_catalog_group_translations
    ADD CONSTRAINT ingredient_catalog_group_locale_unique UNIQUE (ingredient_catalog_group_id, locale);


--
-- Name: ingredient_catalog_group_translations ingredient_catalog_group_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_catalog_group_translations
    ADD CONSTRAINT ingredient_catalog_group_translations_pkey PRIMARY KEY (id);


--
-- Name: ingredient_catalog_groups ingredient_catalog_groups_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_catalog_groups
    ADD CONSTRAINT ingredient_catalog_groups_code_unique UNIQUE (code);


--
-- Name: ingredient_catalog_groups ingredient_catalog_groups_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_catalog_groups
    ADD CONSTRAINT ingredient_catalog_groups_pkey PRIMARY KEY (id);


--
-- Name: ingredient_components ingredient_components_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_components
    ADD CONSTRAINT ingredient_components_pkey PRIMARY KEY (id);


--
-- Name: ingredient_dietary_assessments ingredient_dietary_assessments_ingredient_id_tag_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_dietary_assessments
    ADD CONSTRAINT ingredient_dietary_assessments_ingredient_id_tag_id_unique UNIQUE (ingredient_id, tag_id);


--
-- Name: ingredient_dietary_assessments ingredient_dietary_assessments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_dietary_assessments
    ADD CONSTRAINT ingredient_dietary_assessments_pkey PRIMARY KEY (id);


--
-- Name: ingredient_dietary_profiles ingredient_dietary_profiles_ingredient_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_dietary_profiles
    ADD CONSTRAINT ingredient_dietary_profiles_ingredient_id_unique UNIQUE (ingredient_id);


--
-- Name: ingredient_dietary_profiles ingredient_dietary_profiles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_dietary_profiles
    ADD CONSTRAINT ingredient_dietary_profiles_pkey PRIMARY KEY (id);


--
-- Name: ingredient_group_translations ingredient_group_translations_ingredient_group_id_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_group_translations
    ADD CONSTRAINT ingredient_group_translations_ingredient_group_id_locale_unique UNIQUE (ingredient_group_id, locale);


--
-- Name: ingredient_group_translations ingredient_group_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_group_translations
    ADD CONSTRAINT ingredient_group_translations_pkey PRIMARY KEY (id);


--
-- Name: ingredient_groups ingredient_groups_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_groups
    ADD CONSTRAINT ingredient_groups_pkey PRIMARY KEY (id);


--
-- Name: ingredient_groups ingredient_groups_recipe_id_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_groups
    ADD CONSTRAINT ingredient_groups_recipe_id_id_unique UNIQUE (recipe_id, id);


--
-- Name: ingredient_media ingredient_media_ingredient_id_media_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_media
    ADD CONSTRAINT ingredient_media_ingredient_id_media_id_unique UNIQUE (ingredient_id, media_id);


--
-- Name: ingredient_media ingredient_media_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_media
    ADD CONSTRAINT ingredient_media_pkey PRIMARY KEY (id);


--
-- Name: ingredient_substitution_translations ingredient_sub_translations_sub_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_substitution_translations
    ADD CONSTRAINT ingredient_sub_translations_sub_locale_unique UNIQUE (ingredient_substitution_id, locale);


--
-- Name: ingredient_substitution_translations ingredient_substitution_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_substitution_translations
    ADD CONSTRAINT ingredient_substitution_translations_pkey PRIMARY KEY (id);


--
-- Name: ingredient_substitutions ingredient_substitutions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_substitutions
    ADD CONSTRAINT ingredient_substitutions_pkey PRIMARY KEY (id);


--
-- Name: ingredient_translations ingredient_translations_ingredient_id_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_translations
    ADD CONSTRAINT ingredient_translations_ingredient_id_locale_unique UNIQUE (ingredient_id, locale);


--
-- Name: ingredient_translations ingredient_translations_locale_slug_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_translations
    ADD CONSTRAINT ingredient_translations_locale_slug_unique UNIQUE (locale, slug);


--
-- Name: ingredient_translations ingredient_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_translations
    ADD CONSTRAINT ingredient_translations_pkey PRIMARY KEY (id);


--
-- Name: ingredients ingredients_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredients
    ADD CONSTRAINT ingredients_code_unique UNIQUE (code);


--
-- Name: ingredients ingredients_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredients
    ADD CONSTRAINT ingredients_pkey PRIMARY KEY (id);


--
-- Name: job_batches job_batches_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.job_batches
    ADD CONSTRAINT job_batches_pkey PRIMARY KEY (id);


--
-- Name: jobs jobs_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.jobs
    ADD CONSTRAINT jobs_pkey PRIMARY KEY (id);


--
-- Name: meal_plan_entries meal_plan_entries_id_recipe_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entries
    ADD CONSTRAINT meal_plan_entries_id_recipe_id_unique UNIQUE (id, recipe_id);


--
-- Name: meal_plan_entries meal_plan_entries_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entries
    ADD CONSTRAINT meal_plan_entries_pkey PRIMARY KEY (id);


--
-- Name: meal_plan_entry_component_modes meal_plan_entry_component_modes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_component_modes
    ADD CONSTRAINT meal_plan_entry_component_modes_pkey PRIMARY KEY (id);


--
-- Name: meal_plan_entry_substitutions meal_plan_entry_substitutions_entry_line_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_substitutions
    ADD CONSTRAINT meal_plan_entry_substitutions_entry_line_unique UNIQUE (meal_plan_entry_id, recipe_ingredient_id);


--
-- Name: meal_plan_entry_substitutions meal_plan_entry_substitutions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_substitutions
    ADD CONSTRAINT meal_plan_entry_substitutions_pkey PRIMARY KEY (id);


--
-- Name: meal_plan_shares meal_plan_shares_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_shares
    ADD CONSTRAINT meal_plan_shares_pkey PRIMARY KEY (id);


--
-- Name: meal_plan_shares meal_plan_shares_token_hash_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_shares
    ADD CONSTRAINT meal_plan_shares_token_hash_unique UNIQUE (token_hash);


--
-- Name: meal_plan_template_entries meal_plan_template_entries_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_template_entries
    ADD CONSTRAINT meal_plan_template_entries_pkey PRIMARY KEY (id);


--
-- Name: meal_plan_templates meal_plan_templates_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_templates
    ADD CONSTRAINT meal_plan_templates_pkey PRIMARY KEY (id);


--
-- Name: meal_plans meal_plans_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plans
    ADD CONSTRAINT meal_plans_pkey PRIMARY KEY (id);


--
-- Name: media media_disk_file_path_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.media
    ADD CONSTRAINT media_disk_file_path_unique UNIQUE (disk, file_path);


--
-- Name: media media_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.media
    ADD CONSTRAINT media_pkey PRIMARY KEY (id);


--
-- Name: media_translations media_translations_media_id_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.media_translations
    ADD CONSTRAINT media_translations_media_id_locale_unique UNIQUE (media_id, locale);


--
-- Name: media_translations media_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.media_translations
    ADD CONSTRAINT media_translations_pkey PRIMARY KEY (id);


--
-- Name: migrations migrations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.migrations
    ADD CONSTRAINT migrations_pkey PRIMARY KEY (id);


--
-- Name: model_has_permissions model_has_permissions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.model_has_permissions
    ADD CONSTRAINT model_has_permissions_pkey PRIMARY KEY (permission_id, model_id, model_type);


--
-- Name: model_has_roles model_has_roles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.model_has_roles
    ADD CONSTRAINT model_has_roles_pkey PRIMARY KEY (role_id, model_id, model_type);


--
-- Name: newsletter_campaign_items newsletter_campaign_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaign_items
    ADD CONSTRAINT newsletter_campaign_items_pkey PRIMARY KEY (id);


--
-- Name: newsletter_campaigns newsletter_campaigns_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaigns
    ADD CONSTRAINT newsletter_campaigns_pkey PRIMARY KEY (id);


--
-- Name: newsletter_campaigns newsletter_campaigns_send_key_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaigns
    ADD CONSTRAINT newsletter_campaigns_send_key_unique UNIQUE (send_key);


--
-- Name: newsletter_consent_tokens newsletter_consent_tokens_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_consent_tokens
    ADD CONSTRAINT newsletter_consent_tokens_pkey PRIMARY KEY (id);


--
-- Name: newsletter_consent_tokens newsletter_consent_tokens_token_hash_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_consent_tokens
    ADD CONSTRAINT newsletter_consent_tokens_token_hash_unique UNIQUE (token_hash);


--
-- Name: newsletter_deliveries newsletter_deliveries_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_deliveries
    ADD CONSTRAINT newsletter_deliveries_pkey PRIMARY KEY (id);


--
-- Name: newsletter_deliveries newsletter_delivery_recipient_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_deliveries
    ADD CONSTRAINT newsletter_delivery_recipient_unique UNIQUE (newsletter_campaign_id, newsletter_subscriber_id);


--
-- Name: newsletter_campaign_items newsletter_items_unique_editorial_article_id; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaign_items
    ADD CONSTRAINT newsletter_items_unique_editorial_article_id UNIQUE (newsletter_campaign_id, editorial_article_id);


--
-- Name: newsletter_campaign_items newsletter_items_unique_recipe_id; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaign_items
    ADD CONSTRAINT newsletter_items_unique_recipe_id UNIQUE (newsletter_campaign_id, recipe_id);


--
-- Name: newsletter_campaign_items newsletter_items_unique_recipe_tip_id; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaign_items
    ADD CONSTRAINT newsletter_items_unique_recipe_tip_id UNIQUE (newsletter_campaign_id, recipe_tip_id);


--
-- Name: newsletter_subscribers newsletter_subscribers_email_fingerprint_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_subscribers
    ADD CONSTRAINT newsletter_subscribers_email_fingerprint_unique UNIQUE (email_fingerprint);


--
-- Name: newsletter_subscribers newsletter_subscribers_email_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_subscribers
    ADD CONSTRAINT newsletter_subscribers_email_unique UNIQUE (email);


--
-- Name: newsletter_subscribers newsletter_subscribers_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_subscribers
    ADD CONSTRAINT newsletter_subscribers_pkey PRIMARY KEY (id);


--
-- Name: notifications notifications_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.notifications
    ADD CONSTRAINT notifications_pkey PRIMARY KEY (id);


--
-- Name: password_reset_tokens password_reset_tokens_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.password_reset_tokens
    ADD CONSTRAINT password_reset_tokens_pkey PRIMARY KEY (email);


--
-- Name: permissions permissions_name_guard_name_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.permissions
    ADD CONSTRAINT permissions_name_guard_name_unique UNIQUE (name, guard_name);


--
-- Name: permissions permissions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.permissions
    ADD CONSTRAINT permissions_pkey PRIMARY KEY (id);


--
-- Name: plans plans_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.plans
    ADD CONSTRAINT plans_code_unique UNIQUE (code);


--
-- Name: plans plans_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.plans
    ADD CONSTRAINT plans_pkey PRIMARY KEY (id);


--
-- Name: recipe_category recipe_category_recipe_id_category_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_category
    ADD CONSTRAINT recipe_category_recipe_id_category_id_unique UNIQUE (recipe_id, category_id);


--
-- Name: recipe_cooking_records recipe_cooking_records_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_cooking_records
    ADD CONSTRAINT recipe_cooking_records_pkey PRIMARY KEY (id);


--
-- Name: recipe_derivation_translations recipe_derivation_translations_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivation_translations
    ADD CONSTRAINT recipe_derivation_translations_locale_unique UNIQUE (recipe_derivation_id, locale);


--
-- Name: recipe_derivation_translations recipe_derivation_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivation_translations
    ADD CONSTRAINT recipe_derivation_translations_pkey PRIMARY KEY (id);


--
-- Name: recipe_derivations recipe_derivations_actor_request_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivations
    ADD CONSTRAINT recipe_derivations_actor_request_unique UNIQUE (created_by, idempotency_key);


--
-- Name: recipe_derivations recipe_derivations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivations
    ADD CONSTRAINT recipe_derivations_pkey PRIMARY KEY (id);


--
-- Name: recipe_derivations recipe_derivations_recipe_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivations
    ADD CONSTRAINT recipe_derivations_recipe_id_unique UNIQUE (recipe_id);


--
-- Name: recipe_dietary_claims recipe_dietary_claims_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_dietary_claims
    ADD CONSTRAINT recipe_dietary_claims_pkey PRIMARY KEY (id);


--
-- Name: recipe_favorites recipe_favorites_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_favorites
    ADD CONSTRAINT recipe_favorites_pkey PRIMARY KEY (user_id, recipe_id);


--
-- Name: recipe_ingredient_translations recipe_ingredient_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredient_translations
    ADD CONSTRAINT recipe_ingredient_translations_pkey PRIMARY KEY (id);


--
-- Name: recipe_ingredient_translations recipe_ingredient_translations_recipe_ingredient_id_locale_uniq; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredient_translations
    ADD CONSTRAINT recipe_ingredient_translations_recipe_ingredient_id_locale_uniq UNIQUE (recipe_ingredient_id, locale);


--
-- Name: recipe_ingredients recipe_ingredients_id_recipe_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_id_recipe_id_unique UNIQUE (id, recipe_id);


--
-- Name: recipe_ingredients recipe_ingredients_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_pkey PRIMARY KEY (id);


--
-- Name: recipe_ingredients recipe_ingredients_recipe_id_line_uuid_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_recipe_id_line_uuid_unique UNIQUE (recipe_id, line_uuid);


--
-- Name: recipe_media recipe_media_recipe_id_media_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_media
    ADD CONSTRAINT recipe_media_recipe_id_media_id_unique UNIQUE (recipe_id, media_id);


--
-- Name: recipe_rating_replies recipe_rating_replies_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_rating_replies
    ADD CONSTRAINT recipe_rating_replies_pkey PRIMARY KEY (id);


--
-- Name: recipe_rating_reports recipe_rating_reports_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_rating_reports
    ADD CONSTRAINT recipe_rating_reports_pkey PRIMARY KEY (id);


--
-- Name: recipe_rating_reports recipe_rating_reports_recipe_rating_id_reporter_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_rating_reports
    ADD CONSTRAINT recipe_rating_reports_recipe_rating_id_reporter_id_unique UNIQUE (recipe_rating_id, reporter_id);


--
-- Name: recipe_ratings recipe_ratings_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ratings
    ADD CONSTRAINT recipe_ratings_pkey PRIMARY KEY (id);


--
-- Name: recipe_ratings recipe_ratings_recipe_id_user_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ratings
    ADD CONSTRAINT recipe_ratings_recipe_id_user_id_unique UNIQUE (recipe_id, user_id);


--
-- Name: recipe_reuse_permissions recipe_reuse_permissions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_reuse_permissions
    ADD CONSTRAINT recipe_reuse_permissions_pkey PRIMARY KEY (id);


--
-- Name: recipe_revision_audits recipe_revision_audits_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_audits
    ADD CONSTRAINT recipe_revision_audits_pkey PRIMARY KEY (id);


--
-- Name: recipe_revision_dependencies recipe_revision_dependencies_line_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_dependencies
    ADD CONSTRAINT recipe_revision_dependencies_line_unique UNIQUE (recipe_revision_id, line_uuid);


--
-- Name: recipe_revision_dependencies recipe_revision_dependencies_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_dependencies
    ADD CONSTRAINT recipe_revision_dependencies_pkey PRIMARY KEY (id);


--
-- Name: recipe_revision_media recipe_revision_media_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_media
    ADD CONSTRAINT recipe_revision_media_pkey PRIMARY KEY (id);


--
-- Name: recipe_revision_media recipe_revision_media_recipe_revision_id_media_id_usage_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_media
    ADD CONSTRAINT recipe_revision_media_recipe_revision_id_media_id_usage_unique UNIQUE (recipe_revision_id, media_id, usage);


--
-- Name: recipe_revision_settings recipe_revision_settings_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_settings
    ADD CONSTRAINT recipe_revision_settings_pkey PRIMARY KEY (key);


--
-- Name: recipe_revisions recipe_revisions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revisions
    ADD CONSTRAINT recipe_revisions_pkey PRIMARY KEY (id);


--
-- Name: recipe_revisions recipe_revisions_recipe_id_revision_number_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revisions
    ADD CONSTRAINT recipe_revisions_recipe_id_revision_number_unique UNIQUE (recipe_id, revision_number);


--
-- Name: recipe_revisions recipe_revisions_recipe_identity_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revisions
    ADD CONSTRAINT recipe_revisions_recipe_identity_unique UNIQUE (recipe_id, id);


--
-- Name: recipe_shares recipe_shares_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_shares
    ADD CONSTRAINT recipe_shares_pkey PRIMARY KEY (id);


--
-- Name: recipe_step_group_translations recipe_step_group_translations_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_group_translations
    ADD CONSTRAINT recipe_step_group_translations_locale_unique UNIQUE (recipe_step_group_id, locale);


--
-- Name: recipe_step_group_translations recipe_step_group_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_group_translations
    ADD CONSTRAINT recipe_step_group_translations_pkey PRIMARY KEY (id);


--
-- Name: recipe_step_groups recipe_step_groups_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_groups
    ADD CONSTRAINT recipe_step_groups_pkey PRIMARY KEY (id);


--
-- Name: recipe_step_groups recipe_step_groups_recipe_id_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_groups
    ADD CONSTRAINT recipe_step_groups_recipe_id_id_unique UNIQUE (recipe_id, id);


--
-- Name: recipe_step_media recipe_step_media_recipe_step_id_media_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_media
    ADD CONSTRAINT recipe_step_media_recipe_step_id_media_id_unique UNIQUE (recipe_step_id, media_id);


--
-- Name: recipe_step_translations recipe_step_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_translations
    ADD CONSTRAINT recipe_step_translations_pkey PRIMARY KEY (id);


--
-- Name: recipe_step_translations recipe_step_translations_recipe_step_id_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_translations
    ADD CONSTRAINT recipe_step_translations_recipe_step_id_locale_unique UNIQUE (recipe_step_id, locale);


--
-- Name: recipe_steps recipe_steps_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_steps
    ADD CONSTRAINT recipe_steps_pkey PRIMARY KEY (id);


--
-- Name: recipe_steps recipe_steps_recipe_id_step_number_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_steps
    ADD CONSTRAINT recipe_steps_recipe_id_step_number_unique UNIQUE (recipe_id, step_number);


--
-- Name: recipe_tag recipe_tag_recipe_id_tag_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tag
    ADD CONSTRAINT recipe_tag_recipe_id_tag_id_unique UNIQUE (recipe_id, tag_id);


--
-- Name: recipe_tip_links recipe_tip_links_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tip_links
    ADD CONSTRAINT recipe_tip_links_pkey PRIMARY KEY (recipe_tip_id, recipe_id);


--
-- Name: recipe_tip_translations recipe_tip_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tip_translations
    ADD CONSTRAINT recipe_tip_translations_pkey PRIMARY KEY (id);


--
-- Name: recipe_tip_translations recipe_tip_translations_recipe_tip_id_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tip_translations
    ADD CONSTRAINT recipe_tip_translations_recipe_tip_id_locale_unique UNIQUE (recipe_tip_id, locale);


--
-- Name: recipe_tips recipe_tips_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tips
    ADD CONSTRAINT recipe_tips_pkey PRIMARY KEY (id);


--
-- Name: recipe_translations recipe_translations_locale_slug_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_translations
    ADD CONSTRAINT recipe_translations_locale_slug_unique UNIQUE (locale, slug);


--
-- Name: recipe_translations recipe_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_translations
    ADD CONSTRAINT recipe_translations_pkey PRIMARY KEY (id);


--
-- Name: recipe_translations recipe_translations_recipe_id_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_translations
    ADD CONSTRAINT recipe_translations_recipe_id_locale_unique UNIQUE (recipe_id, locale);


--
-- Name: recipe_yields recipe_yields_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_yields
    ADD CONSTRAINT recipe_yields_pkey PRIMARY KEY (id);


--
-- Name: recipe_yields recipe_yields_recipe_id_basis_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_yields
    ADD CONSTRAINT recipe_yields_recipe_id_basis_unique UNIQUE (recipe_id, basis);


--
-- Name: recipes recipes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipes
    ADD CONSTRAINT recipes_pkey PRIMARY KEY (id);


--
-- Name: role_has_permissions role_has_permissions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.role_has_permissions
    ADD CONSTRAINT role_has_permissions_pkey PRIMARY KEY (permission_id, role_id);


--
-- Name: roles roles_name_guard_name_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.roles
    ADD CONSTRAINT roles_name_guard_name_unique UNIQUE (name, guard_name);


--
-- Name: roles roles_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.roles
    ADD CONSTRAINT roles_pkey PRIMARY KEY (id);


--
-- Name: scaling_mode_translations scaling_mode_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.scaling_mode_translations
    ADD CONSTRAINT scaling_mode_translations_pkey PRIMARY KEY (id);


--
-- Name: scaling_mode_translations scaling_mode_translations_scaling_mode_id_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.scaling_mode_translations
    ADD CONSTRAINT scaling_mode_translations_scaling_mode_id_locale_unique UNIQUE (scaling_mode_id, locale);


--
-- Name: scaling_modes scaling_modes_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.scaling_modes
    ADD CONSTRAINT scaling_modes_code_unique UNIQUE (code);


--
-- Name: scaling_modes scaling_modes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.scaling_modes
    ADD CONSTRAINT scaling_modes_pkey PRIMARY KEY (id);


--
-- Name: sessions sessions_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.sessions
    ADD CONSTRAINT sessions_pkey PRIMARY KEY (id);


--
-- Name: shopping_list_items shopping_list_items_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.shopping_list_items
    ADD CONSTRAINT shopping_list_items_pkey PRIMARY KEY (id);


--
-- Name: shopping_list_items shopping_list_items_shopping_list_id_generated_key_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.shopping_list_items
    ADD CONSTRAINT shopping_list_items_shopping_list_id_generated_key_unique UNIQUE (shopping_list_id, generated_key);


--
-- Name: shopping_lists shopping_lists_meal_plan_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.shopping_lists
    ADD CONSTRAINT shopping_lists_meal_plan_id_unique UNIQUE (meal_plan_id);


--
-- Name: shopping_lists shopping_lists_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.shopping_lists
    ADD CONSTRAINT shopping_lists_pkey PRIMARY KEY (id);


--
-- Name: tag_translations tag_translations_locale_slug_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tag_translations
    ADD CONSTRAINT tag_translations_locale_slug_unique UNIQUE (locale, slug);


--
-- Name: tag_translations tag_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tag_translations
    ADD CONSTRAINT tag_translations_pkey PRIMARY KEY (id);


--
-- Name: tag_translations tag_translations_tag_id_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tag_translations
    ADD CONSTRAINT tag_translations_tag_id_locale_unique UNIQUE (tag_id, locale);


--
-- Name: tags tags_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tags
    ADD CONSTRAINT tags_code_unique UNIQUE (code);


--
-- Name: tags tags_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tags
    ADD CONSTRAINT tags_pkey PRIMARY KEY (id);


--
-- Name: unit_translations unit_translations_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.unit_translations
    ADD CONSTRAINT unit_translations_pkey PRIMARY KEY (id);


--
-- Name: unit_translations unit_translations_unit_id_locale_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.unit_translations
    ADD CONSTRAINT unit_translations_unit_id_locale_unique UNIQUE (unit_id, locale);


--
-- Name: units units_code_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.units
    ADD CONSTRAINT units_code_unique UNIQUE (code);


--
-- Name: units units_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.units
    ADD CONSTRAINT units_pkey PRIMARY KEY (id);


--
-- Name: user_entitlements user_entitlements_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_entitlements
    ADD CONSTRAINT user_entitlements_pkey PRIMARY KEY (id);


--
-- Name: user_entitlements user_entitlements_user_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_entitlements
    ADD CONSTRAINT user_entitlements_user_id_unique UNIQUE (user_id);


--
-- Name: user_recipe_ingredient_changes user_recipe_ingredient_changes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_ingredient_changes
    ADD CONSTRAINT user_recipe_ingredient_changes_pkey PRIMARY KEY (id);


--
-- Name: user_recipe_ingredient_changes user_recipe_ingredient_changes_user_id_recipe_ingredient_id_uni; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_ingredient_changes
    ADD CONSTRAINT user_recipe_ingredient_changes_user_id_recipe_ingredient_id_uni UNIQUE (user_id, recipe_ingredient_id);


--
-- Name: user_recipe_notes user_recipe_notes_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_notes
    ADD CONSTRAINT user_recipe_notes_pkey PRIMARY KEY (id);


--
-- Name: user_recipe_notes user_recipe_notes_user_id_recipe_id_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_notes
    ADD CONSTRAINT user_recipe_notes_user_id_recipe_id_unique UNIQUE (user_id, recipe_id);


--
-- Name: users users_email_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_email_unique UNIQUE (email);


--
-- Name: users users_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.users
    ADD CONSTRAINT users_pkey PRIMARY KEY (id);


--
-- Name: analytics_daily_metrics_metric_code_metric_date_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX analytics_daily_metrics_metric_code_metric_date_index ON public.analytics_daily_metrics USING btree (metric_code, metric_date);


--
-- Name: analytics_events_occurred_at_metric_code_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX analytics_events_occurred_at_metric_code_index ON public.analytics_events USING btree (occurred_at, metric_code);


--
-- Name: analytics_events_subject_type_subject_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX analytics_events_subject_type_subject_id_index ON public.analytics_events USING btree (subject_type, subject_id);


--
-- Name: analytics_receipts_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX analytics_receipts_created_at_index ON public.analytics_receipts USING btree (created_at);


--
-- Name: archived_meal_plan_entry_substitutions_meal_plan_entry_id_recip; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX archived_meal_plan_entry_substitutions_meal_plan_entry_id_recip ON public.archived_meal_plan_entry_substitutions USING btree (meal_plan_entry_id, recipe_id);


--
-- Name: archived_personal_ingredient_changes_user_id_recipe_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX archived_personal_ingredient_changes_user_id_recipe_id_index ON public.archived_personal_ingredient_changes USING btree (user_id, recipe_id);


--
-- Name: article_ingredient_links_ingredient_id_editorial_article_id_ind; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX article_ingredient_links_ingredient_id_editorial_article_id_ind ON public.article_ingredient_links USING btree (ingredient_id, editorial_article_id);


--
-- Name: article_recipe_links_recipe_id_editorial_article_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX article_recipe_links_recipe_id_editorial_article_id_index ON public.article_recipe_links USING btree (recipe_id, editorial_article_id);


--
-- Name: article_tip_links_recipe_tip_id_editorial_article_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX article_tip_links_recipe_tip_id_editorial_article_id_index ON public.article_tip_links USING btree (recipe_tip_id, editorial_article_id);


--
-- Name: batch_cooks_household_id_created_by_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX batch_cooks_household_id_created_by_index ON public.batch_cooks USING btree (household_id, created_by);


--
-- Name: batch_cooks_recipe_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX batch_cooks_recipe_id_index ON public.batch_cooks USING btree (recipe_id);


--
-- Name: batch_cooks_source_entry_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX batch_cooks_source_entry_unique ON public.batch_cooks USING btree (source_entry_id) WHERE (source_entry_id IS NOT NULL);


--
-- Name: cache_expiration_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cache_expiration_index ON public.cache USING btree (expiration);


--
-- Name: cache_locks_expiration_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cache_locks_expiration_index ON public.cache_locks USING btree (expiration);


--
-- Name: categories_parent_id_sort_order_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX categories_parent_id_sort_order_index ON public.categories USING btree (parent_id, sort_order);


--
-- Name: category_translations_name_search_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX category_translations_name_search_idx ON public.category_translations USING gin (public.f_unaccent(lower((name)::text)) public.gin_trgm_ops);


--
-- Name: contributor_requests_one_pending_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX contributor_requests_one_pending_unique ON public.contributor_requests USING btree (user_id) WHERE ((status)::text = 'pending'::text);


--
-- Name: contributor_requests_status_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX contributor_requests_status_created_at_index ON public.contributor_requests USING btree (status, created_at);


--
-- Name: cooking_record_photos_is_published_moderation_status_created_at; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cooking_record_photos_is_published_moderation_status_created_at ON public.cooking_record_photos USING btree (is_published, moderation_status, created_at);


--
-- Name: cooking_records_recipe_timeline_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cooking_records_recipe_timeline_idx ON public.recipe_cooking_records USING btree (recipe_id, cooked_at);


--
-- Name: cooking_records_session_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cooking_records_session_idx ON public.recipe_cooking_records USING btree (cooking_session_id);


--
-- Name: cooking_records_user_history_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cooking_records_user_history_idx ON public.recipe_cooking_records USING btree (user_id, recipe_id, cooked_at);


--
-- Name: cooking_records_user_timeline_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cooking_records_user_timeline_idx ON public.recipe_cooking_records USING btree (user_id, cooked_at);


--
-- Name: cooking_sessions_recipe_revision_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cooking_sessions_recipe_revision_id_index ON public.cooking_sessions USING btree (recipe_revision_id);


--
-- Name: cooking_sessions_resume_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX cooking_sessions_resume_index ON public.cooking_sessions USING btree (user_id, recipe_id, status, updated_at);


--
-- Name: dietary_claim_audits_dietary_claim_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX dietary_claim_audits_dietary_claim_id_created_at_index ON public.dietary_claim_audits USING btree (dietary_claim_id, created_at);


--
-- Name: dietary_claim_audits_recipe_id_tag_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX dietary_claim_audits_recipe_id_tag_id_index ON public.dietary_claim_audits USING btree (recipe_id, tag_id);


--
-- Name: editorial_articles_status_published_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX editorial_articles_status_published_at_index ON public.editorial_articles USING btree (status, published_at);


--
-- Name: failed_jobs_connection_queue_failed_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX failed_jobs_connection_queue_failed_at_index ON public.failed_jobs USING btree (connection, queue, failed_at);


--
-- Name: household_invitations_household_id_email_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX household_invitations_household_id_email_index ON public.household_invitations USING btree (household_id, email);


--
-- Name: household_invitations_pending_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX household_invitations_pending_unique ON public.household_invitations USING btree (household_id, email) WHERE ((accepted_at IS NULL) AND (revoked_at IS NULL));


--
-- Name: household_members_one_owner; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX household_members_one_owner ON public.household_members USING btree (household_id) WHERE ((role)::text = 'owner'::text);


--
-- Name: household_members_user_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX household_members_user_id_index ON public.household_members USING btree (user_id);


--
-- Name: ingredient_aliases_normalized_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX ingredient_aliases_normalized_unique ON public.ingredient_aliases USING btree (ingredient_id, locale, lower((alias)::text));


--
-- Name: ingredient_aliases_search_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ingredient_aliases_search_idx ON public.ingredient_aliases USING gin (public.f_unaccent(lower((alias)::text)) public.gin_trgm_ops);


--
-- Name: ingredient_allergen_assessments_allergen_code_presence_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ingredient_allergen_assessments_allergen_code_presence_index ON public.ingredient_allergen_assessments USING btree (allergen_code, presence);


--
-- Name: ingredient_components_ingredient_id_component_ingredient_id_ind; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ingredient_components_ingredient_id_component_ingredient_id_ind ON public.ingredient_components USING btree (ingredient_id, component_ingredient_id);


--
-- Name: ingredient_dietary_assessments_tag_id_outcome_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ingredient_dietary_assessments_tag_id_outcome_index ON public.ingredient_dietary_assessments USING btree (tag_id, outcome);


--
-- Name: ingredient_groups_recipe_id_sort_order_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ingredient_groups_recipe_id_sort_order_index ON public.ingredient_groups USING btree (recipe_id, sort_order);


--
-- Name: ingredient_media_ingredient_id_sort_order_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ingredient_media_ingredient_id_sort_order_index ON public.ingredient_media USING btree (ingredient_id, sort_order);


--
-- Name: ingredient_media_media_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ingredient_media_media_id_index ON public.ingredient_media USING btree (media_id);


--
-- Name: ingredient_media_primary_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX ingredient_media_primary_unique ON public.ingredient_media USING btree (ingredient_id) WHERE ((role)::text = 'primary'::text);


--
-- Name: ingredient_media_thumbnail_media_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ingredient_media_thumbnail_media_id_index ON public.ingredient_media USING btree (thumbnail_media_id);


--
-- Name: ingredient_substitutions_global_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX ingredient_substitutions_global_unique ON public.ingredient_substitutions USING btree (ingredient_id, replacement_ingredient_id) WHERE (recipe_id IS NULL);


--
-- Name: ingredient_substitutions_recipe_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX ingredient_substitutions_recipe_unique ON public.ingredient_substitutions USING btree (ingredient_id, replacement_ingredient_id, recipe_id) WHERE (recipe_id IS NOT NULL);


--
-- Name: ingredient_substitutions_status_recipe_id_ingredient_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ingredient_substitutions_status_recipe_id_ingredient_id_index ON public.ingredient_substitutions USING btree (status, recipe_id, ingredient_id);


--
-- Name: ingredient_translations_locale_name_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX ingredient_translations_locale_name_unique ON public.ingredient_translations USING btree (locale, lower((name)::text));


--
-- Name: ingredient_translations_name_search_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ingredient_translations_name_search_idx ON public.ingredient_translations USING gin (public.f_unaccent(lower((name)::text)) public.gin_trgm_ops);


--
-- Name: ingredients_catalog_group_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX ingredients_catalog_group_id_index ON public.ingredients USING btree (catalog_group_id);


--
-- Name: jobs_queue_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX jobs_queue_index ON public.jobs USING btree (queue);


--
-- Name: meal_plan_entries_batch_cook_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX meal_plan_entries_batch_cook_id_index ON public.meal_plan_entries USING btree (batch_cook_id);


--
-- Name: meal_plan_entries_meal_plan_id_planned_on_meal_type_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX meal_plan_entries_meal_plan_id_planned_on_meal_type_index ON public.meal_plan_entries USING btree (meal_plan_id, planned_on, meal_type);


--
-- Name: meal_plan_entries_recipe_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX meal_plan_entries_recipe_id_index ON public.meal_plan_entries USING btree (recipe_id);


--
-- Name: meal_plan_shares_created_by_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX meal_plan_shares_created_by_index ON public.meal_plan_shares USING btree (created_by);


--
-- Name: meal_plan_shares_expires_at_revoked_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX meal_plan_shares_expires_at_revoked_at_index ON public.meal_plan_shares USING btree (expires_at, revoked_at);


--
-- Name: meal_plan_shares_meal_plan_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX meal_plan_shares_meal_plan_id_index ON public.meal_plan_shares USING btree (meal_plan_id);


--
-- Name: meal_plan_template_entries_meal_plan_template_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX meal_plan_template_entries_meal_plan_template_id_index ON public.meal_plan_template_entries USING btree (meal_plan_template_id);


--
-- Name: meal_plan_template_entries_recipe_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX meal_plan_template_entries_recipe_id_index ON public.meal_plan_template_entries USING btree (recipe_id);


--
-- Name: meal_plan_template_entries_slot_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX meal_plan_template_entries_slot_unique ON public.meal_plan_template_entries USING btree (meal_plan_template_id, recipe_id, day_of_week, meal_type);


--
-- Name: meal_plan_templates_household_id_created_by_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX meal_plan_templates_household_id_created_by_index ON public.meal_plan_templates USING btree (household_id, created_by);


--
-- Name: meal_plans_household_week_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX meal_plans_household_week_unique ON public.meal_plans USING btree (household_id, week_start) WHERE (household_id IS NOT NULL);


--
-- Name: meal_plans_personal_week_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX meal_plans_personal_week_unique ON public.meal_plans USING btree (created_by, week_start) WHERE (household_id IS NULL);


--
-- Name: model_has_permissions_model_id_model_type_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX model_has_permissions_model_id_model_type_index ON public.model_has_permissions USING btree (model_id, model_type);


--
-- Name: model_has_roles_model_id_model_type_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX model_has_roles_model_id_model_type_index ON public.model_has_roles USING btree (model_id, model_type);


--
-- Name: newsletter_campaigns_status_scheduled_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX newsletter_campaigns_status_scheduled_at_index ON public.newsletter_campaigns USING btree (status, scheduled_at);


--
-- Name: newsletter_consent_subscriber_purpose; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX newsletter_consent_subscriber_purpose ON public.newsletter_consent_tokens USING btree (newsletter_subscriber_id, purpose);


--
-- Name: newsletter_consent_tokens_expires_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX newsletter_consent_tokens_expires_at_index ON public.newsletter_consent_tokens USING btree (expires_at);


--
-- Name: newsletter_delivery_campaign_status; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX newsletter_delivery_campaign_status ON public.newsletter_deliveries USING btree (newsletter_campaign_id, status);


--
-- Name: newsletter_items_order; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX newsletter_items_order ON public.newsletter_campaign_items USING btree (newsletter_campaign_id, sort_order);


--
-- Name: newsletter_lower_email_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX newsletter_lower_email_unique ON public.newsletter_subscribers USING btree (lower((email)::text)) WHERE (email IS NOT NULL);


--
-- Name: newsletter_subscribers_status_locale_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX newsletter_subscribers_status_locale_id_index ON public.newsletter_subscribers USING btree (status, locale, id);


--
-- Name: notifications_notifiable_type_notifiable_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX notifications_notifiable_type_notifiable_id_index ON public.notifications USING btree (notifiable_type, notifiable_id);


--
-- Name: recipe_category_category_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_category_category_id_index ON public.recipe_category USING btree (category_id);


--
-- Name: recipe_dietary_claims_revision_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_dietary_claims_revision_status_index ON public.recipe_dietary_claims USING btree (recipe_id, status);


--
-- Name: recipe_dietary_claims_revision_tag_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX recipe_dietary_claims_revision_tag_unique ON public.recipe_dietary_claims USING btree (recipe_revision_id, tag_id) WHERE (recipe_revision_id IS NOT NULL);


--
-- Name: recipe_dietary_claims_status_reviewed_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_dietary_claims_status_reviewed_at_index ON public.recipe_dietary_claims USING btree (status, reviewed_at);


--
-- Name: recipe_dietary_claims_tag_id_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_dietary_claims_tag_id_status_index ON public.recipe_dietary_claims USING btree (tag_id, status);


--
-- Name: recipe_dietary_claims_unrevised_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX recipe_dietary_claims_unrevised_unique ON public.recipe_dietary_claims USING btree (recipe_id, tag_id) WHERE (recipe_revision_id IS NULL);


--
-- Name: recipe_favorites_recipe_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_favorites_recipe_id_index ON public.recipe_favorites USING btree (recipe_id);


--
-- Name: recipe_ingredients_component_recipe_revision_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_ingredients_component_recipe_revision_id_index ON public.recipe_ingredients USING btree (component_recipe_revision_id);


--
-- Name: recipe_ingredients_ingredient_id_recipe_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_ingredients_ingredient_id_recipe_id_index ON public.recipe_ingredients USING btree (ingredient_id, recipe_id);


--
-- Name: recipe_ingredients_recipe_id_sort_order_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_ingredients_recipe_id_sort_order_index ON public.recipe_ingredients USING btree (recipe_id, sort_order);


--
-- Name: recipe_ingredients_unit_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_ingredients_unit_id_index ON public.recipe_ingredients USING btree (unit_id);


--
-- Name: recipe_media_media_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_media_media_id_index ON public.recipe_media USING btree (media_id);


--
-- Name: recipe_media_one_cover_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX recipe_media_one_cover_unique ON public.recipe_media USING btree (recipe_id) WHERE ((role)::text = 'cover'::text);


--
-- Name: recipe_media_recipe_id_role_sort_order_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_media_recipe_id_role_sort_order_index ON public.recipe_media USING btree (recipe_id, role, sort_order);


--
-- Name: recipe_rating_replies_recipe_rating_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_rating_replies_recipe_rating_id_created_at_index ON public.recipe_rating_replies USING btree (recipe_rating_id, created_at);


--
-- Name: recipe_rating_replies_status_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_rating_replies_status_created_at_index ON public.recipe_rating_replies USING btree (status, created_at);


--
-- Name: recipe_rating_reports_status_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_rating_reports_status_created_at_index ON public.recipe_rating_reports USING btree (status, created_at);


--
-- Name: recipe_ratings_cooking_record_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_ratings_cooking_record_id_index ON public.recipe_ratings USING btree (cooking_record_id);


--
-- Name: recipe_ratings_recipe_id_rating_status_review_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_ratings_recipe_id_rating_status_review_status_index ON public.recipe_ratings USING btree (recipe_id, rating_status, review_status);


--
-- Name: recipe_reuse_permissions_source_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_reuse_permissions_source_index ON public.recipe_reuse_permissions USING btree (recipe_id, recipe_revision_id, id);


--
-- Name: recipe_revision_audits_recipe_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_revision_audits_recipe_id_created_at_index ON public.recipe_revision_audits USING btree (recipe_id, created_at);


--
-- Name: recipe_revision_audits_recipe_revision_id_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_revision_audits_recipe_revision_id_created_at_index ON public.recipe_revision_audits USING btree (recipe_revision_id, created_at);


--
-- Name: recipe_revision_dependencies_component_recipe_revision_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_revision_dependencies_component_recipe_revision_id_index ON public.recipe_revision_dependencies USING btree (component_recipe_revision_id);


--
-- Name: recipe_revision_media_media_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_revision_media_media_id_index ON public.recipe_revision_media USING btree (media_id);


--
-- Name: recipe_revisions_one_open_per_recipe; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX recipe_revisions_one_open_per_recipe ON public.recipe_revisions USING btree (recipe_id) WHERE ((status)::text = ANY ((ARRAY['draft'::character varying, 'in_review'::character varying])::text[]));


--
-- Name: recipe_revisions_one_published_per_recipe; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX recipe_revisions_one_published_per_recipe ON public.recipe_revisions USING btree (recipe_id) WHERE ((status)::text = 'published'::text);


--
-- Name: recipe_revisions_recipe_id_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_revisions_recipe_id_status_index ON public.recipe_revisions USING btree (recipe_id, status);


--
-- Name: recipe_shares_active_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX recipe_shares_active_unique ON public.recipe_shares USING btree (recipe_id, user_id) WHERE (revoked_at IS NULL);


--
-- Name: recipe_shares_user_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_shares_user_id_index ON public.recipe_shares USING btree (user_id);


--
-- Name: recipe_step_groups_order_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_step_groups_order_index ON public.recipe_step_groups USING btree (recipe_id, "position", id);


--
-- Name: recipe_step_media_media_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_step_media_media_id_index ON public.recipe_step_media USING btree (media_id);


--
-- Name: recipe_step_media_one_video_per_step_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX recipe_step_media_one_video_per_step_unique ON public.recipe_step_media USING btree (recipe_step_id) WHERE ((kind)::text = 'video'::text);


--
-- Name: recipe_step_media_recipe_step_id_sort_order_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_step_media_recipe_step_id_sort_order_index ON public.recipe_step_media USING btree (recipe_step_id, sort_order);


--
-- Name: recipe_steps_group_order_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_steps_group_order_index ON public.recipe_steps USING btree (recipe_id, recipe_step_group_id, step_number);


--
-- Name: recipe_tag_tag_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_tag_tag_id_index ON public.recipe_tag USING btree (tag_id);


--
-- Name: recipe_tip_links_recipe_id_recipe_tip_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_tip_links_recipe_id_recipe_tip_id_index ON public.recipe_tip_links USING btree (recipe_id, recipe_tip_id);


--
-- Name: recipe_tips_status_published_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_tips_status_published_at_index ON public.recipe_tips USING btree (status, published_at);


--
-- Name: recipe_translations_locale_recipe_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_translations_locale_recipe_id_index ON public.recipe_translations USING btree (locale, recipe_id);


--
-- Name: recipe_translations_summary_search_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_translations_summary_search_idx ON public.recipe_translations USING gin (public.f_unaccent(lower(summary)) public.gin_trgm_ops);


--
-- Name: recipe_translations_title_search_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipe_translations_title_search_idx ON public.recipe_translations USING gin (public.f_unaccent(lower((title)::text)) public.gin_trgm_ops);


--
-- Name: recipes_author_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipes_author_id_index ON public.recipes USING btree (author_id);


--
-- Name: recipes_created_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipes_created_at_index ON public.recipes USING btree (created_at);


--
-- Name: recipes_derived_from_recipe_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipes_derived_from_recipe_id_index ON public.recipes USING btree (derived_from_recipe_id);


--
-- Name: recipes_status_published_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipes_status_published_at_index ON public.recipes USING btree (status, published_at);


--
-- Name: recipes_status_submitted_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipes_status_submitted_at_index ON public.recipes USING btree (status, submitted_at);


--
-- Name: recipes_updated_at_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipes_updated_at_index ON public.recipes USING btree (updated_at);


--
-- Name: recipes_visibility_status_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX recipes_visibility_status_index ON public.recipes USING btree (visibility, status);


--
-- Name: sessions_last_activity_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sessions_last_activity_index ON public.sessions USING btree (last_activity);


--
-- Name: sessions_user_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX sessions_user_id_index ON public.sessions USING btree (user_id);


--
-- Name: shopping_list_items_shopping_list_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX shopping_list_items_shopping_list_id_index ON public.shopping_list_items USING btree (shopping_list_id);


--
-- Name: tag_translations_name_search_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX tag_translations_name_search_idx ON public.tag_translations USING gin (public.f_unaccent(lower((name)::text)) public.gin_trgm_ops);


--
-- Name: tags_classification_is_active_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX tags_classification_is_active_index ON public.tags USING btree (classification, is_active);


--
-- Name: tags_group_code_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX tags_group_code_index ON public.tags USING btree (group_code);


--
-- Name: unit_translations_locale_name_unique; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX unit_translations_locale_name_unique ON public.unit_translations USING btree (locale, lower((name)::text));


--
-- Name: user_recipe_ingredient_changes_user_id_recipe_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX user_recipe_ingredient_changes_user_id_recipe_id_index ON public.user_recipe_ingredient_changes USING btree (user_id, recipe_id);


--
-- Name: user_recipe_notes_recipe_id_index; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX user_recipe_notes_recipe_id_index ON public.user_recipe_notes USING btree (recipe_id);


--
-- Name: cooking_sessions cooking_sessions_identity_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER cooking_sessions_identity_guard BEFORE INSERT OR UPDATE ON public.cooking_sessions FOR EACH ROW EXECUTE FUNCTION public.cooking_sessions_identity_guard();


--
-- Name: dietary_claim_audits dietary_claim_audits_no_truncate; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER dietary_claim_audits_no_truncate BEFORE TRUNCATE ON public.dietary_claim_audits FOR EACH STATEMENT EXECUTE FUNCTION public.dietary_claim_audits_immutable();


--
-- Name: dietary_claim_audits dietary_claim_audits_no_update; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER dietary_claim_audits_no_update BEFORE DELETE OR UPDATE ON public.dietary_claim_audits FOR EACH ROW EXECUTE FUNCTION public.dietary_claim_audits_immutable();


--
-- Name: ingredient_group_translations ingredient_group_translations_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER ingredient_group_translations_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.ingredient_group_translations FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: ingredient_groups ingredient_groups_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER ingredient_groups_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.ingredient_groups FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: meal_plan_shares meal_plan_share_snapshot_immutable; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER meal_plan_share_snapshot_immutable BEFORE UPDATE ON public.meal_plan_shares FOR EACH ROW EXECUTE FUNCTION public.prevent_meal_plan_share_snapshot_mutation();


--
-- Name: media media_retained_identity_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER media_retained_identity_guard BEFORE UPDATE ON public.media FOR EACH ROW EXECUTE FUNCTION public.media_retained_identity_guard();


--
-- Name: recipe_category recipe_category_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_category_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_category FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipe_derivations recipe_derivations_no_truncate; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_derivations_no_truncate BEFORE TRUNCATE ON public.recipe_derivations FOR EACH STATEMENT EXECUTE FUNCTION public.recipe_derivation_provenance_guard();


--
-- Name: recipe_derivations recipe_derivations_provenance_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_derivations_provenance_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_derivations FOR EACH ROW EXECUTE FUNCTION public.recipe_derivation_provenance_guard();


--
-- Name: recipe_ingredient_translations recipe_ingredient_translations_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_ingredient_translations_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_ingredient_translations FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipe_ingredients recipe_ingredients_archive_dependents; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_ingredients_archive_dependents BEFORE DELETE ON public.recipe_ingredients FOR EACH ROW EXECUTE FUNCTION public.archive_recipe_ingredient_dependents();


--
-- Name: recipe_ingredients recipe_ingredients_component_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_ingredients_component_guard BEFORE INSERT OR UPDATE ON public.recipe_ingredients FOR EACH ROW EXECUTE FUNCTION public.recipe_component_line_guard();


--
-- Name: recipe_ingredients recipe_ingredients_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_ingredients_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_ingredients FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipe_media recipe_media_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_media_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_media FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipe_revisions recipe_retained_dependencies_on_insert; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_retained_dependencies_on_insert AFTER INSERT ON public.recipe_revisions FOR EACH ROW WHEN (((new.status)::text = 'retained'::text)) EXECUTE FUNCTION public.recipe_retained_dependencies_on_insert();


--
-- Name: recipe_revisions recipe_retained_revision_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_retained_revision_guard BEFORE DELETE OR UPDATE ON public.recipe_revisions FOR EACH ROW EXECUTE FUNCTION public.recipe_retained_revision_guard();


--
-- Name: recipe_reuse_permissions recipe_reuse_permissions_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_reuse_permissions_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_reuse_permissions FOR EACH ROW EXECUTE FUNCTION public.recipe_reuse_permission_guard();


--
-- Name: recipe_reuse_permissions recipe_reuse_permissions_no_truncate; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_reuse_permissions_no_truncate BEFORE TRUNCATE ON public.recipe_reuse_permissions FOR EACH STATEMENT EXECUTE FUNCTION public.recipe_reuse_permission_guard();


--
-- Name: recipe_revision_audits recipe_revision_audits_immutability; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_revision_audits_immutability BEFORE DELETE OR UPDATE ON public.recipe_revision_audits FOR EACH ROW EXECUTE FUNCTION public.recipe_revision_audits_append_only();


--
-- Name: recipe_revision_dependencies recipe_revision_dependencies_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_revision_dependencies_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_revision_dependencies FOR EACH ROW EXECUTE FUNCTION public.recipe_revision_dependency_guard();


--
-- Name: recipe_revisions recipe_revisions_immutability; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_revisions_immutability BEFORE DELETE OR UPDATE ON public.recipe_revisions FOR EACH ROW EXECUTE FUNCTION public.recipe_revisions_enforce_immutability();


--
-- Name: recipe_step_group_translations recipe_step_group_translations_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_step_group_translations_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_step_group_translations FOR EACH ROW EXECUTE FUNCTION public.recipe_step_group_translation_guard();


--
-- Name: recipe_step_groups recipe_step_groups_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_step_groups_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_step_groups FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipe_step_media recipe_step_media_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_step_media_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_step_media FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipe_step_translations recipe_step_translations_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_step_translations_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_step_translations FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipe_steps recipe_steps_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_steps_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_steps FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipe_tag recipe_tag_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_tag_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_tag FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipe_translations recipe_translations_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_translations_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_translations FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipe_yields recipe_yields_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_yields_content_guard BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_yields FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipe_yields recipe_yields_measurement_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipe_yields_measurement_guard BEFORE INSERT OR UPDATE ON public.recipe_yields FOR EACH ROW EXECUTE FUNCTION public.recipe_yield_measurement_guard();


--
-- Name: recipes recipes_content_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipes_content_guard BEFORE UPDATE ON public.recipes FOR EACH ROW EXECUTE FUNCTION public.recipe_content_guard();


--
-- Name: recipes recipes_derivation_source_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER recipes_derivation_source_guard BEFORE INSERT OR UPDATE ON public.recipes FOR EACH ROW EXECUTE FUNCTION public.recipe_derivation_source_guard();


--
-- Name: recipes recipes_require_derivation_provenance; Type: TRIGGER; Schema: public; Owner: -
--

CREATE CONSTRAINT TRIGGER recipes_require_derivation_provenance AFTER INSERT OR UPDATE ON public.recipes DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION public.recipe_derivation_requires_provenance();


--
-- Name: units units_recipe_yield_guard; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER units_recipe_yield_guard BEFORE UPDATE ON public.units FOR EACH ROW EXECUTE FUNCTION public.units_recipe_yield_guard();


--
-- Name: recipe_revisions variation_revision_context_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_revision_context_freeze BEFORE UPDATE ON public.recipe_revisions FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: ingredient_group_translations variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.ingredient_group_translations FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: ingredient_groups variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.ingredient_groups FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipe_category variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_category FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipe_derivation_translations variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_derivation_translations FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipe_ingredient_translations variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_ingredient_translations FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipe_ingredients variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_ingredients FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipe_media variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_media FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipe_step_media variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_step_media FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipe_step_translations variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_step_translations FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipe_steps variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_steps FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipe_tag variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_tag FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipe_translations variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_translations FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipe_yields variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipe_yields FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: recipes variation_submission_freeze; Type: TRIGGER; Schema: public; Owner: -
--

CREATE TRIGGER variation_submission_freeze BEFORE INSERT OR DELETE OR UPDATE ON public.recipes FOR EACH ROW EXECUTE FUNCTION public.variation_submission_freeze();


--
-- Name: archived_personal_ingredient_changes archived_personal_ingredient_changes_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.archived_personal_ingredient_changes
    ADD CONSTRAINT archived_personal_ingredient_changes_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: article_ingredient_links article_ingredient_links_editorial_article_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.article_ingredient_links
    ADD CONSTRAINT article_ingredient_links_editorial_article_id_foreign FOREIGN KEY (editorial_article_id) REFERENCES public.editorial_articles(id) ON DELETE CASCADE;


--
-- Name: article_ingredient_links article_ingredient_links_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.article_ingredient_links
    ADD CONSTRAINT article_ingredient_links_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES public.ingredients(id) ON DELETE CASCADE;


--
-- Name: article_recipe_links article_recipe_links_editorial_article_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.article_recipe_links
    ADD CONSTRAINT article_recipe_links_editorial_article_id_foreign FOREIGN KEY (editorial_article_id) REFERENCES public.editorial_articles(id) ON DELETE CASCADE;


--
-- Name: article_recipe_links article_recipe_links_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.article_recipe_links
    ADD CONSTRAINT article_recipe_links_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: article_tip_links article_tip_links_editorial_article_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.article_tip_links
    ADD CONSTRAINT article_tip_links_editorial_article_id_foreign FOREIGN KEY (editorial_article_id) REFERENCES public.editorial_articles(id) ON DELETE CASCADE;


--
-- Name: article_tip_links article_tip_links_recipe_tip_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.article_tip_links
    ADD CONSTRAINT article_tip_links_recipe_tip_id_foreign FOREIGN KEY (recipe_tip_id) REFERENCES public.recipe_tips(id) ON DELETE CASCADE;


--
-- Name: batch_cook_movements batch_cook_movements_batch_cook_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cook_movements
    ADD CONSTRAINT batch_cook_movements_batch_cook_id_foreign FOREIGN KEY (batch_cook_id) REFERENCES public.batch_cooks(id) ON DELETE CASCADE;


--
-- Name: batch_cook_movements batch_cook_movements_meal_plan_entry_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cook_movements
    ADD CONSTRAINT batch_cook_movements_meal_plan_entry_id_foreign FOREIGN KEY (meal_plan_entry_id) REFERENCES public.meal_plan_entries(id) ON DELETE SET NULL;


--
-- Name: batch_cook_movements batch_cook_movements_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cook_movements
    ADD CONSTRAINT batch_cook_movements_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: batch_cooks batch_cooks_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cooks
    ADD CONSTRAINT batch_cooks_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: batch_cooks batch_cooks_household_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cooks
    ADD CONSTRAINT batch_cooks_household_id_foreign FOREIGN KEY (household_id) REFERENCES public.households(id) ON DELETE CASCADE;


--
-- Name: batch_cooks batch_cooks_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cooks
    ADD CONSTRAINT batch_cooks_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: batch_cooks batch_cooks_recipe_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cooks
    ADD CONSTRAINT batch_cooks_recipe_revision_id_foreign FOREIGN KEY (recipe_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE SET NULL;


--
-- Name: batch_cooks batch_cooks_source_entry_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.batch_cooks
    ADD CONSTRAINT batch_cooks_source_entry_id_foreign FOREIGN KEY (source_entry_id) REFERENCES public.meal_plan_entries(id) ON DELETE SET NULL;


--
-- Name: categories categories_media_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.categories
    ADD CONSTRAINT categories_media_id_foreign FOREIGN KEY (media_id) REFERENCES public.media(id) ON DELETE SET NULL;


--
-- Name: categories categories_parent_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.categories
    ADD CONSTRAINT categories_parent_id_foreign FOREIGN KEY (parent_id) REFERENCES public.categories(id) ON DELETE RESTRICT;


--
-- Name: category_translations category_translations_category_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.category_translations
    ADD CONSTRAINT category_translations_category_id_foreign FOREIGN KEY (category_id) REFERENCES public.categories(id) ON DELETE CASCADE;


--
-- Name: contributor_requests contributor_requests_reviewed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.contributor_requests
    ADD CONSTRAINT contributor_requests_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: contributor_requests contributor_requests_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.contributor_requests
    ADD CONSTRAINT contributor_requests_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: cooking_record_photos cooking_record_photos_cooking_record_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cooking_record_photos
    ADD CONSTRAINT cooking_record_photos_cooking_record_id_foreign FOREIGN KEY (cooking_record_id) REFERENCES public.recipe_cooking_records(id) ON DELETE CASCADE;


--
-- Name: cooking_record_photos cooking_record_photos_media_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cooking_record_photos
    ADD CONSTRAINT cooking_record_photos_media_id_foreign FOREIGN KEY (media_id) REFERENCES public.media(id) ON DELETE CASCADE;


--
-- Name: cooking_sessions cooking_sessions_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cooking_sessions
    ADD CONSTRAINT cooking_sessions_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE RESTRICT;


--
-- Name: cooking_sessions cooking_sessions_recipe_revision_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cooking_sessions
    ADD CONSTRAINT cooking_sessions_recipe_revision_foreign FOREIGN KEY (recipe_id, recipe_revision_id) REFERENCES public.recipe_revisions(recipe_id, id) ON DELETE RESTRICT;


--
-- Name: cooking_sessions cooking_sessions_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.cooking_sessions
    ADD CONSTRAINT cooking_sessions_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: difficulty_translations difficulty_translations_difficulty_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.difficulty_translations
    ADD CONSTRAINT difficulty_translations_difficulty_id_foreign FOREIGN KEY (difficulty_id) REFERENCES public.difficulties(id) ON DELETE CASCADE;


--
-- Name: editorial_article_translations editorial_article_translations_editorial_article_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_article_translations
    ADD CONSTRAINT editorial_article_translations_editorial_article_id_foreign FOREIGN KEY (editorial_article_id) REFERENCES public.editorial_articles(id) ON DELETE CASCADE;


--
-- Name: editorial_article_versions editorial_article_versions_approved_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_article_versions
    ADD CONSTRAINT editorial_article_versions_approved_by_foreign FOREIGN KEY (approved_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: editorial_article_versions editorial_article_versions_editorial_article_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_article_versions
    ADD CONSTRAINT editorial_article_versions_editorial_article_id_foreign FOREIGN KEY (editorial_article_id) REFERENCES public.editorial_articles(id) ON DELETE CASCADE;


--
-- Name: editorial_articles editorial_articles_author_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_articles
    ADD CONSTRAINT editorial_articles_author_id_foreign FOREIGN KEY (author_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: editorial_articles editorial_articles_category_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_articles
    ADD CONSTRAINT editorial_articles_category_id_foreign FOREIGN KEY (category_id) REFERENCES public.categories(id) ON DELETE SET NULL;


--
-- Name: editorial_articles editorial_articles_hero_media_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.editorial_articles
    ADD CONSTRAINT editorial_articles_hero_media_id_foreign FOREIGN KEY (hero_media_id) REFERENCES public.media(id) ON DELETE SET NULL;


--
-- Name: meal_plan_entry_substitutions entry_substitution_entry_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_substitutions
    ADD CONSTRAINT entry_substitution_entry_foreign FOREIGN KEY (meal_plan_entry_id) REFERENCES public.meal_plan_entries(id) ON DELETE CASCADE;


--
-- Name: household_invitations household_invitations_accepted_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.household_invitations
    ADD CONSTRAINT household_invitations_accepted_by_foreign FOREIGN KEY (accepted_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: household_invitations household_invitations_household_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.household_invitations
    ADD CONSTRAINT household_invitations_household_id_foreign FOREIGN KEY (household_id) REFERENCES public.households(id) ON DELETE CASCADE;


--
-- Name: household_invitations household_invitations_invited_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.household_invitations
    ADD CONSTRAINT household_invitations_invited_by_foreign FOREIGN KEY (invited_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: household_members household_members_household_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.household_members
    ADD CONSTRAINT household_members_household_id_foreign FOREIGN KEY (household_id) REFERENCES public.households(id) ON DELETE CASCADE;


--
-- Name: household_members household_members_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.household_members
    ADD CONSTRAINT household_members_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: ingredient_aliases ingredient_aliases_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_aliases
    ADD CONSTRAINT ingredient_aliases_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES public.ingredients(id) ON DELETE CASCADE;


--
-- Name: ingredient_allergen_assessments ingredient_allergen_assessments_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_allergen_assessments
    ADD CONSTRAINT ingredient_allergen_assessments_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES public.ingredients(id) ON DELETE CASCADE;


--
-- Name: ingredient_allergen_assessments ingredient_allergen_assessments_reviewed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_allergen_assessments
    ADD CONSTRAINT ingredient_allergen_assessments_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: ingredient_catalog_group_translations ingredient_catalog_group_translations_ingredient_catalog_group_; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_catalog_group_translations
    ADD CONSTRAINT ingredient_catalog_group_translations_ingredient_catalog_group_ FOREIGN KEY (ingredient_catalog_group_id) REFERENCES public.ingredient_catalog_groups(id) ON DELETE CASCADE;


--
-- Name: ingredient_components ingredient_components_component_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_components
    ADD CONSTRAINT ingredient_components_component_ingredient_id_foreign FOREIGN KEY (component_ingredient_id) REFERENCES public.ingredients(id) ON DELETE RESTRICT;


--
-- Name: ingredient_components ingredient_components_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_components
    ADD CONSTRAINT ingredient_components_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES public.ingredients(id) ON DELETE CASCADE;


--
-- Name: ingredient_dietary_assessments ingredient_dietary_assessments_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_dietary_assessments
    ADD CONSTRAINT ingredient_dietary_assessments_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES public.ingredients(id) ON DELETE CASCADE;


--
-- Name: ingredient_dietary_assessments ingredient_dietary_assessments_reviewed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_dietary_assessments
    ADD CONSTRAINT ingredient_dietary_assessments_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: ingredient_dietary_assessments ingredient_dietary_assessments_tag_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_dietary_assessments
    ADD CONSTRAINT ingredient_dietary_assessments_tag_id_foreign FOREIGN KEY (tag_id) REFERENCES public.tags(id) ON DELETE RESTRICT;


--
-- Name: ingredient_dietary_profiles ingredient_dietary_profiles_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_dietary_profiles
    ADD CONSTRAINT ingredient_dietary_profiles_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES public.ingredients(id) ON DELETE CASCADE;


--
-- Name: ingredient_dietary_profiles ingredient_dietary_profiles_reviewed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_dietary_profiles
    ADD CONSTRAINT ingredient_dietary_profiles_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: ingredient_group_translations ingredient_group_translations_ingredient_group_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_group_translations
    ADD CONSTRAINT ingredient_group_translations_ingredient_group_id_foreign FOREIGN KEY (ingredient_group_id) REFERENCES public.ingredient_groups(id) ON DELETE CASCADE;


--
-- Name: ingredient_groups ingredient_groups_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_groups
    ADD CONSTRAINT ingredient_groups_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: ingredient_media ingredient_media_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_media
    ADD CONSTRAINT ingredient_media_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES public.ingredients(id) ON DELETE CASCADE;


--
-- Name: ingredient_media ingredient_media_media_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_media
    ADD CONSTRAINT ingredient_media_media_id_foreign FOREIGN KEY (media_id) REFERENCES public.media(id) ON DELETE RESTRICT;


--
-- Name: ingredient_media ingredient_media_rights_confirmed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_media
    ADD CONSTRAINT ingredient_media_rights_confirmed_by_foreign FOREIGN KEY (rights_confirmed_by) REFERENCES public.users(id) ON DELETE RESTRICT;


--
-- Name: ingredient_media ingredient_media_thumbnail_media_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_media
    ADD CONSTRAINT ingredient_media_thumbnail_media_id_foreign FOREIGN KEY (thumbnail_media_id) REFERENCES public.media(id) ON DELETE RESTRICT;


--
-- Name: ingredient_substitution_translations ingredient_sub_translations_sub_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_substitution_translations
    ADD CONSTRAINT ingredient_sub_translations_sub_id_foreign FOREIGN KEY (ingredient_substitution_id) REFERENCES public.ingredient_substitutions(id) ON DELETE CASCADE;


--
-- Name: ingredient_substitutions ingredient_substitutions_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_substitutions
    ADD CONSTRAINT ingredient_substitutions_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES public.ingredients(id) ON DELETE RESTRICT;


--
-- Name: ingredient_substitutions ingredient_substitutions_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_substitutions
    ADD CONSTRAINT ingredient_substitutions_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: ingredient_substitutions ingredient_substitutions_replacement_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_substitutions
    ADD CONSTRAINT ingredient_substitutions_replacement_ingredient_id_foreign FOREIGN KEY (replacement_ingredient_id) REFERENCES public.ingredients(id) ON DELETE RESTRICT;


--
-- Name: ingredient_substitutions ingredient_substitutions_validated_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_substitutions
    ADD CONSTRAINT ingredient_substitutions_validated_revision_id_foreign FOREIGN KEY (validated_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE SET NULL;


--
-- Name: ingredient_translations ingredient_translations_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredient_translations
    ADD CONSTRAINT ingredient_translations_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES public.ingredients(id) ON DELETE CASCADE;


--
-- Name: ingredients ingredients_catalog_group_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredients
    ADD CONSTRAINT ingredients_catalog_group_id_foreign FOREIGN KEY (catalog_group_id) REFERENCES public.ingredient_catalog_groups(id) ON DELETE RESTRICT;


--
-- Name: ingredients ingredients_default_unit_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.ingredients
    ADD CONSTRAINT ingredients_default_unit_id_foreign FOREIGN KEY (default_unit_id) REFERENCES public.units(id) ON DELETE RESTRICT;


--
-- Name: meal_plan_entries meal_plan_entries_added_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entries
    ADD CONSTRAINT meal_plan_entries_added_by_foreign FOREIGN KEY (added_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: meal_plan_entries meal_plan_entries_batch_cook_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entries
    ADD CONSTRAINT meal_plan_entries_batch_cook_id_foreign FOREIGN KEY (batch_cook_id) REFERENCES public.batch_cooks(id) ON DELETE CASCADE;


--
-- Name: meal_plan_entries meal_plan_entries_meal_plan_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entries
    ADD CONSTRAINT meal_plan_entries_meal_plan_id_foreign FOREIGN KEY (meal_plan_id) REFERENCES public.meal_plans(id) ON DELETE CASCADE;


--
-- Name: meal_plan_entries meal_plan_entries_planned_recipe_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entries
    ADD CONSTRAINT meal_plan_entries_planned_recipe_revision_id_foreign FOREIGN KEY (planned_recipe_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE SET NULL;


--
-- Name: meal_plan_entries meal_plan_entries_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entries
    ADD CONSTRAINT meal_plan_entries_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: meal_plan_entry_component_modes meal_plan_entry_component_modes_meal_plan_entry_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_component_modes
    ADD CONSTRAINT meal_plan_entry_component_modes_meal_plan_entry_id_foreign FOREIGN KEY (meal_plan_entry_id) REFERENCES public.meal_plan_entries(id) ON DELETE CASCADE;


--
-- Name: meal_plan_entry_substitutions meal_plan_entry_substitutions_confirmed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_substitutions
    ADD CONSTRAINT meal_plan_entry_substitutions_confirmed_by_foreign FOREIGN KEY (confirmed_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: meal_plan_entry_substitutions meal_plan_entry_substitutions_ingredient_substitution_id_foreig; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_substitutions
    ADD CONSTRAINT meal_plan_entry_substitutions_ingredient_substitution_id_foreig FOREIGN KEY (ingredient_substitution_id) REFERENCES public.ingredient_substitutions(id) ON DELETE CASCADE;


--
-- Name: meal_plan_entry_substitutions meal_plan_entry_substitutions_line_recipe_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_substitutions
    ADD CONSTRAINT meal_plan_entry_substitutions_line_recipe_foreign FOREIGN KEY (recipe_ingredient_id, recipe_id) REFERENCES public.recipe_ingredients(id, recipe_id) ON DELETE CASCADE;


--
-- Name: meal_plan_entry_substitutions meal_plan_entry_substitutions_replacement_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_entry_substitutions
    ADD CONSTRAINT meal_plan_entry_substitutions_replacement_ingredient_id_foreign FOREIGN KEY (replacement_ingredient_id) REFERENCES public.ingredients(id) ON DELETE RESTRICT;


--
-- Name: meal_plan_shares meal_plan_shares_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_shares
    ADD CONSTRAINT meal_plan_shares_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: meal_plan_shares meal_plan_shares_meal_plan_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_shares
    ADD CONSTRAINT meal_plan_shares_meal_plan_id_foreign FOREIGN KEY (meal_plan_id) REFERENCES public.meal_plans(id) ON DELETE SET NULL;


--
-- Name: meal_plan_template_entries meal_plan_template_entries_meal_plan_template_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_template_entries
    ADD CONSTRAINT meal_plan_template_entries_meal_plan_template_id_foreign FOREIGN KEY (meal_plan_template_id) REFERENCES public.meal_plan_templates(id) ON DELETE CASCADE;


--
-- Name: meal_plan_template_entries meal_plan_template_entries_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_template_entries
    ADD CONSTRAINT meal_plan_template_entries_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: meal_plan_templates meal_plan_templates_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_templates
    ADD CONSTRAINT meal_plan_templates_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: meal_plan_templates meal_plan_templates_household_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plan_templates
    ADD CONSTRAINT meal_plan_templates_household_id_foreign FOREIGN KEY (household_id) REFERENCES public.households(id) ON DELETE CASCADE;


--
-- Name: meal_plans meal_plans_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plans
    ADD CONSTRAINT meal_plans_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: meal_plans meal_plans_household_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.meal_plans
    ADD CONSTRAINT meal_plans_household_id_foreign FOREIGN KEY (household_id) REFERENCES public.households(id) ON DELETE CASCADE;


--
-- Name: media_translations media_translations_media_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.media_translations
    ADD CONSTRAINT media_translations_media_id_foreign FOREIGN KEY (media_id) REFERENCES public.media(id) ON DELETE CASCADE;


--
-- Name: model_has_permissions model_has_permissions_permission_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.model_has_permissions
    ADD CONSTRAINT model_has_permissions_permission_id_foreign FOREIGN KEY (permission_id) REFERENCES public.permissions(id) ON DELETE CASCADE;


--
-- Name: model_has_roles model_has_roles_role_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.model_has_roles
    ADD CONSTRAINT model_has_roles_role_id_foreign FOREIGN KEY (role_id) REFERENCES public.roles(id) ON DELETE CASCADE;


--
-- Name: newsletter_campaign_items newsletter_campaign_items_editorial_article_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaign_items
    ADD CONSTRAINT newsletter_campaign_items_editorial_article_id_foreign FOREIGN KEY (editorial_article_id) REFERENCES public.editorial_articles(id) ON DELETE CASCADE;


--
-- Name: newsletter_campaign_items newsletter_campaign_items_newsletter_campaign_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaign_items
    ADD CONSTRAINT newsletter_campaign_items_newsletter_campaign_id_foreign FOREIGN KEY (newsletter_campaign_id) REFERENCES public.newsletter_campaigns(id) ON DELETE CASCADE;


--
-- Name: newsletter_campaign_items newsletter_campaign_items_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaign_items
    ADD CONSTRAINT newsletter_campaign_items_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: newsletter_campaign_items newsletter_campaign_items_recipe_tip_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaign_items
    ADD CONSTRAINT newsletter_campaign_items_recipe_tip_id_foreign FOREIGN KEY (recipe_tip_id) REFERENCES public.recipe_tips(id) ON DELETE CASCADE;


--
-- Name: newsletter_campaigns newsletter_campaigns_approved_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaigns
    ADD CONSTRAINT newsletter_campaigns_approved_by_foreign FOREIGN KEY (approved_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: newsletter_campaigns newsletter_campaigns_author_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaigns
    ADD CONSTRAINT newsletter_campaigns_author_id_foreign FOREIGN KEY (author_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: newsletter_campaigns newsletter_campaigns_release_authorized_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_campaigns
    ADD CONSTRAINT newsletter_campaigns_release_authorized_by_foreign FOREIGN KEY (release_authorized_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: newsletter_consent_tokens newsletter_consent_tokens_newsletter_subscriber_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_consent_tokens
    ADD CONSTRAINT newsletter_consent_tokens_newsletter_subscriber_id_foreign FOREIGN KEY (newsletter_subscriber_id) REFERENCES public.newsletter_subscribers(id) ON DELETE CASCADE;


--
-- Name: newsletter_deliveries newsletter_deliveries_newsletter_campaign_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_deliveries
    ADD CONSTRAINT newsletter_deliveries_newsletter_campaign_id_foreign FOREIGN KEY (newsletter_campaign_id) REFERENCES public.newsletter_campaigns(id) ON DELETE CASCADE;


--
-- Name: newsletter_deliveries newsletter_deliveries_newsletter_subscriber_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.newsletter_deliveries
    ADD CONSTRAINT newsletter_deliveries_newsletter_subscriber_id_foreign FOREIGN KEY (newsletter_subscriber_id) REFERENCES public.newsletter_subscribers(id) ON DELETE SET NULL;


--
-- Name: recipe_category recipe_category_category_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_category
    ADD CONSTRAINT recipe_category_category_id_foreign FOREIGN KEY (category_id) REFERENCES public.categories(id) ON DELETE CASCADE;


--
-- Name: recipe_category recipe_category_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_category
    ADD CONSTRAINT recipe_category_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_cooking_records recipe_cooking_records_cooking_session_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_cooking_records
    ADD CONSTRAINT recipe_cooking_records_cooking_session_id_foreign FOREIGN KEY (cooking_session_id) REFERENCES public.cooking_sessions(id) ON DELETE CASCADE;


--
-- Name: recipe_cooking_records recipe_cooking_records_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_cooking_records
    ADD CONSTRAINT recipe_cooking_records_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_cooking_records recipe_cooking_records_recipe_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_cooking_records
    ADD CONSTRAINT recipe_cooking_records_recipe_revision_id_foreign FOREIGN KEY (recipe_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE CASCADE;


--
-- Name: recipe_cooking_records recipe_cooking_records_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_cooking_records
    ADD CONSTRAINT recipe_cooking_records_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: recipe_derivation_translations recipe_derivation_translations_recipe_derivation_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivation_translations
    ADD CONSTRAINT recipe_derivation_translations_recipe_derivation_id_foreign FOREIGN KEY (recipe_derivation_id) REFERENCES public.recipe_derivations(id) ON DELETE CASCADE;


--
-- Name: recipe_derivations recipe_derivations_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivations
    ADD CONSTRAINT recipe_derivations_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recipe_derivations recipe_derivations_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivations
    ADD CONSTRAINT recipe_derivations_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_derivations recipe_derivations_source_permission_evidence_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivations
    ADD CONSTRAINT recipe_derivations_source_permission_evidence_id_foreign FOREIGN KEY (source_permission_evidence_id) REFERENCES public.recipe_reuse_permissions(id) ON DELETE RESTRICT;


--
-- Name: recipe_derivations recipe_derivations_source_recipe_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_derivations
    ADD CONSTRAINT recipe_derivations_source_recipe_revision_id_foreign FOREIGN KEY (source_recipe_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE RESTRICT;


--
-- Name: recipe_dietary_claims recipe_dietary_claims_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_dietary_claims
    ADD CONSTRAINT recipe_dietary_claims_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_dietary_claims recipe_dietary_claims_recipe_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_dietary_claims
    ADD CONSTRAINT recipe_dietary_claims_recipe_revision_id_foreign FOREIGN KEY (recipe_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE SET NULL;


--
-- Name: recipe_dietary_claims recipe_dietary_claims_reviewed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_dietary_claims
    ADD CONSTRAINT recipe_dietary_claims_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recipe_dietary_claims recipe_dietary_claims_suggested_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_dietary_claims
    ADD CONSTRAINT recipe_dietary_claims_suggested_by_foreign FOREIGN KEY (suggested_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recipe_dietary_claims recipe_dietary_claims_tag_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_dietary_claims
    ADD CONSTRAINT recipe_dietary_claims_tag_id_foreign FOREIGN KEY (tag_id) REFERENCES public.tags(id) ON DELETE RESTRICT;


--
-- Name: recipe_favorites recipe_favorites_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_favorites
    ADD CONSTRAINT recipe_favorites_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_favorites recipe_favorites_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_favorites
    ADD CONSTRAINT recipe_favorites_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: recipe_ingredient_translations recipe_ingredient_translations_recipe_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredient_translations
    ADD CONSTRAINT recipe_ingredient_translations_recipe_ingredient_id_foreign FOREIGN KEY (recipe_ingredient_id) REFERENCES public.recipe_ingredients(id) ON DELETE CASCADE;


--
-- Name: recipe_ingredients recipe_ingredients_component_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_component_recipe_id_foreign FOREIGN KEY (component_recipe_id) REFERENCES public.recipes(id) ON DELETE RESTRICT;


--
-- Name: recipe_ingredients recipe_ingredients_component_revision_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_component_revision_foreign FOREIGN KEY (component_recipe_id, component_recipe_revision_id) REFERENCES public.recipe_revisions(recipe_id, id) ON DELETE RESTRICT;


--
-- Name: recipe_ingredients recipe_ingredients_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES public.ingredients(id) ON DELETE RESTRICT;


--
-- Name: recipe_ingredients recipe_ingredients_prepared_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_prepared_ingredient_id_foreign FOREIGN KEY (prepared_ingredient_id) REFERENCES public.ingredients(id) ON DELETE RESTRICT;


--
-- Name: recipe_ingredients recipe_ingredients_prepared_unit_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_prepared_unit_id_foreign FOREIGN KEY (prepared_unit_id) REFERENCES public.units(id) ON DELETE RESTRICT;


--
-- Name: recipe_ingredients recipe_ingredients_recipe_group_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_recipe_group_foreign FOREIGN KEY (recipe_id, ingredient_group_id) REFERENCES public.ingredient_groups(recipe_id, id) ON DELETE RESTRICT;


--
-- Name: recipe_ingredients recipe_ingredients_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_ingredients recipe_ingredients_scaling_mode_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_scaling_mode_foreign FOREIGN KEY (scaling_mode) REFERENCES public.scaling_modes(code) ON UPDATE CASCADE ON DELETE RESTRICT;


--
-- Name: recipe_ingredients recipe_ingredients_unit_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ingredients
    ADD CONSTRAINT recipe_ingredients_unit_id_foreign FOREIGN KEY (unit_id) REFERENCES public.units(id) ON DELETE RESTRICT;


--
-- Name: recipe_media recipe_media_media_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_media
    ADD CONSTRAINT recipe_media_media_id_foreign FOREIGN KEY (media_id) REFERENCES public.media(id) ON DELETE CASCADE;


--
-- Name: recipe_media recipe_media_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_media
    ADD CONSTRAINT recipe_media_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_rating_replies recipe_rating_replies_recipe_rating_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_rating_replies
    ADD CONSTRAINT recipe_rating_replies_recipe_rating_id_foreign FOREIGN KEY (recipe_rating_id) REFERENCES public.recipe_ratings(id) ON DELETE CASCADE;


--
-- Name: recipe_rating_replies recipe_rating_replies_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_rating_replies
    ADD CONSTRAINT recipe_rating_replies_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: recipe_rating_reports recipe_rating_reports_recipe_rating_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_rating_reports
    ADD CONSTRAINT recipe_rating_reports_recipe_rating_id_foreign FOREIGN KEY (recipe_rating_id) REFERENCES public.recipe_ratings(id) ON DELETE CASCADE;


--
-- Name: recipe_rating_reports recipe_rating_reports_reporter_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_rating_reports
    ADD CONSTRAINT recipe_rating_reports_reporter_id_foreign FOREIGN KEY (reporter_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: recipe_ratings recipe_ratings_cooking_record_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ratings
    ADD CONSTRAINT recipe_ratings_cooking_record_id_foreign FOREIGN KEY (cooking_record_id) REFERENCES public.recipe_cooking_records(id) ON DELETE SET NULL;


--
-- Name: recipe_ratings recipe_ratings_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ratings
    ADD CONSTRAINT recipe_ratings_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_ratings recipe_ratings_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_ratings
    ADD CONSTRAINT recipe_ratings_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: recipe_reuse_permissions recipe_reuse_permissions_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_reuse_permissions
    ADD CONSTRAINT recipe_reuse_permissions_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE RESTRICT;


--
-- Name: recipe_reuse_permissions recipe_reuse_permissions_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_reuse_permissions
    ADD CONSTRAINT recipe_reuse_permissions_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE RESTRICT;


--
-- Name: recipe_reuse_permissions recipe_reuse_permissions_recipe_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_reuse_permissions
    ADD CONSTRAINT recipe_reuse_permissions_recipe_revision_id_foreign FOREIGN KEY (recipe_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE RESTRICT;


--
-- Name: recipe_reuse_permissions recipe_reuse_permissions_reviewed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_reuse_permissions
    ADD CONSTRAINT recipe_reuse_permissions_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id) ON DELETE RESTRICT;


--
-- Name: recipe_reuse_permissions recipe_reuse_permissions_supersedes_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_reuse_permissions
    ADD CONSTRAINT recipe_reuse_permissions_supersedes_id_foreign FOREIGN KEY (supersedes_id) REFERENCES public.recipe_reuse_permissions(id) ON DELETE RESTRICT;


--
-- Name: recipe_reuse_permissions recipe_reuse_permissions_suspended_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_reuse_permissions
    ADD CONSTRAINT recipe_reuse_permissions_suspended_by_foreign FOREIGN KEY (suspended_by) REFERENCES public.users(id) ON DELETE RESTRICT;


--
-- Name: recipe_revision_audits recipe_revision_audits_actor_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_audits
    ADD CONSTRAINT recipe_revision_audits_actor_id_foreign FOREIGN KEY (actor_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recipe_revision_audits recipe_revision_audits_recipe_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_audits
    ADD CONSTRAINT recipe_revision_audits_recipe_revision_id_foreign FOREIGN KEY (recipe_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE SET NULL;


--
-- Name: recipe_revision_dependencies recipe_revision_dependencies_component_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_dependencies
    ADD CONSTRAINT recipe_revision_dependencies_component_recipe_id_foreign FOREIGN KEY (component_recipe_id) REFERENCES public.recipes(id) ON DELETE RESTRICT;


--
-- Name: recipe_revision_dependencies recipe_revision_dependencies_recipe_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_dependencies
    ADD CONSTRAINT recipe_revision_dependencies_recipe_revision_id_foreign FOREIGN KEY (recipe_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE CASCADE;


--
-- Name: recipe_revision_dependencies recipe_revision_dependencies_source_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_dependencies
    ADD CONSTRAINT recipe_revision_dependencies_source_foreign FOREIGN KEY (component_recipe_id, component_recipe_revision_id) REFERENCES public.recipe_revisions(recipe_id, id) ON DELETE RESTRICT;


--
-- Name: recipe_revision_media recipe_revision_media_media_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_media
    ADD CONSTRAINT recipe_revision_media_media_id_foreign FOREIGN KEY (media_id) REFERENCES public.media(id) ON DELETE RESTRICT;


--
-- Name: recipe_revision_media recipe_revision_media_recipe_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revision_media
    ADD CONSTRAINT recipe_revision_media_recipe_revision_id_foreign FOREIGN KEY (recipe_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE CASCADE;


--
-- Name: recipe_revisions recipe_revisions_base_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revisions
    ADD CONSTRAINT recipe_revisions_base_revision_id_foreign FOREIGN KEY (base_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE SET NULL;


--
-- Name: recipe_revisions recipe_revisions_created_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revisions
    ADD CONSTRAINT recipe_revisions_created_by_foreign FOREIGN KEY (created_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recipe_revisions recipe_revisions_published_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revisions
    ADD CONSTRAINT recipe_revisions_published_by_foreign FOREIGN KEY (published_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recipe_revisions recipe_revisions_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revisions
    ADD CONSTRAINT recipe_revisions_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_revisions recipe_revisions_restored_from_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revisions
    ADD CONSTRAINT recipe_revisions_restored_from_revision_id_foreign FOREIGN KEY (restored_from_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE SET NULL;


--
-- Name: recipe_revisions recipe_revisions_reviewed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revisions
    ADD CONSTRAINT recipe_revisions_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recipe_revisions recipe_revisions_submitted_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_revisions
    ADD CONSTRAINT recipe_revisions_submitted_by_foreign FOREIGN KEY (submitted_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recipe_shares recipe_shares_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_shares
    ADD CONSTRAINT recipe_shares_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_shares recipe_shares_shared_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_shares
    ADD CONSTRAINT recipe_shares_shared_by_foreign FOREIGN KEY (shared_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recipe_shares recipe_shares_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_shares
    ADD CONSTRAINT recipe_shares_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: recipe_step_group_translations recipe_step_group_translations_recipe_step_group_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_group_translations
    ADD CONSTRAINT recipe_step_group_translations_recipe_step_group_id_foreign FOREIGN KEY (recipe_step_group_id) REFERENCES public.recipe_step_groups(id) ON DELETE CASCADE;


--
-- Name: recipe_step_groups recipe_step_groups_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_groups
    ADD CONSTRAINT recipe_step_groups_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_step_media recipe_step_media_media_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_media
    ADD CONSTRAINT recipe_step_media_media_id_foreign FOREIGN KEY (media_id) REFERENCES public.media(id) ON DELETE CASCADE;


--
-- Name: recipe_step_media recipe_step_media_recipe_step_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_media
    ADD CONSTRAINT recipe_step_media_recipe_step_id_foreign FOREIGN KEY (recipe_step_id) REFERENCES public.recipe_steps(id) ON DELETE CASCADE;


--
-- Name: recipe_step_translations recipe_step_translations_recipe_step_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_step_translations
    ADD CONSTRAINT recipe_step_translations_recipe_step_id_foreign FOREIGN KEY (recipe_step_id) REFERENCES public.recipe_steps(id) ON DELETE CASCADE;


--
-- Name: recipe_steps recipe_steps_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_steps
    ADD CONSTRAINT recipe_steps_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_steps recipe_steps_recipe_step_group_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_steps
    ADD CONSTRAINT recipe_steps_recipe_step_group_foreign FOREIGN KEY (recipe_id, recipe_step_group_id) REFERENCES public.recipe_step_groups(recipe_id, id) ON DELETE RESTRICT;


--
-- Name: recipe_tag recipe_tag_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tag
    ADD CONSTRAINT recipe_tag_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_tag recipe_tag_tag_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tag
    ADD CONSTRAINT recipe_tag_tag_id_foreign FOREIGN KEY (tag_id) REFERENCES public.tags(id) ON DELETE CASCADE;


--
-- Name: recipe_tip_links recipe_tip_links_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tip_links
    ADD CONSTRAINT recipe_tip_links_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_tip_links recipe_tip_links_recipe_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tip_links
    ADD CONSTRAINT recipe_tip_links_recipe_revision_id_foreign FOREIGN KEY (recipe_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE CASCADE;


--
-- Name: recipe_tip_links recipe_tip_links_recipe_tip_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tip_links
    ADD CONSTRAINT recipe_tip_links_recipe_tip_id_foreign FOREIGN KEY (recipe_tip_id) REFERENCES public.recipe_tips(id) ON DELETE CASCADE;


--
-- Name: recipe_tip_translations recipe_tip_translations_recipe_tip_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tip_translations
    ADD CONSTRAINT recipe_tip_translations_recipe_tip_id_foreign FOREIGN KEY (recipe_tip_id) REFERENCES public.recipe_tips(id) ON DELETE CASCADE;


--
-- Name: recipe_tips recipe_tips_approved_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tips
    ADD CONSTRAINT recipe_tips_approved_by_foreign FOREIGN KEY (approved_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recipe_tips recipe_tips_author_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_tips
    ADD CONSTRAINT recipe_tips_author_id_foreign FOREIGN KEY (author_id) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: recipe_translations recipe_translations_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_translations
    ADD CONSTRAINT recipe_translations_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_yields recipe_yields_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_yields
    ADD CONSTRAINT recipe_yields_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: recipe_yields recipe_yields_unit_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_yields
    ADD CONSTRAINT recipe_yields_unit_id_foreign FOREIGN KEY (unit_id) REFERENCES public.units(id) ON DELETE RESTRICT;


--
-- Name: recipe_yields recipe_yields_verified_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipe_yields
    ADD CONSTRAINT recipe_yields_verified_by_foreign FOREIGN KEY (verified_by) REFERENCES public.users(id) ON DELETE RESTRICT;


--
-- Name: recipes recipes_author_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipes
    ADD CONSTRAINT recipes_author_id_foreign FOREIGN KEY (author_id) REFERENCES public.users(id) ON DELETE RESTRICT;


--
-- Name: recipes recipes_current_revision_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipes
    ADD CONSTRAINT recipes_current_revision_id_foreign FOREIGN KEY (current_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE SET NULL;


--
-- Name: recipes recipes_derived_from_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipes
    ADD CONSTRAINT recipes_derived_from_recipe_id_foreign FOREIGN KEY (derived_from_recipe_id) REFERENCES public.recipes(id) ON DELETE RESTRICT;


--
-- Name: recipes recipes_difficulty_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipes
    ADD CONSTRAINT recipes_difficulty_foreign FOREIGN KEY (difficulty) REFERENCES public.difficulties(code) ON UPDATE CASCADE ON DELETE RESTRICT;


--
-- Name: recipes recipes_reviewed_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.recipes
    ADD CONSTRAINT recipes_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: role_has_permissions role_has_permissions_permission_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.role_has_permissions
    ADD CONSTRAINT role_has_permissions_permission_id_foreign FOREIGN KEY (permission_id) REFERENCES public.permissions(id) ON DELETE CASCADE;


--
-- Name: role_has_permissions role_has_permissions_role_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.role_has_permissions
    ADD CONSTRAINT role_has_permissions_role_id_foreign FOREIGN KEY (role_id) REFERENCES public.roles(id) ON DELETE CASCADE;


--
-- Name: scaling_mode_translations scaling_mode_translations_scaling_mode_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.scaling_mode_translations
    ADD CONSTRAINT scaling_mode_translations_scaling_mode_id_foreign FOREIGN KEY (scaling_mode_id) REFERENCES public.scaling_modes(id) ON DELETE CASCADE;


--
-- Name: shopping_list_items shopping_list_items_checked_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.shopping_list_items
    ADD CONSTRAINT shopping_list_items_checked_by_foreign FOREIGN KEY (checked_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: shopping_list_items shopping_list_items_ingredient_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.shopping_list_items
    ADD CONSTRAINT shopping_list_items_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES public.ingredients(id) ON DELETE CASCADE;


--
-- Name: shopping_list_items shopping_list_items_shopping_list_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.shopping_list_items
    ADD CONSTRAINT shopping_list_items_shopping_list_id_foreign FOREIGN KEY (shopping_list_id) REFERENCES public.shopping_lists(id) ON DELETE CASCADE;


--
-- Name: shopping_list_items shopping_list_items_unit_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.shopping_list_items
    ADD CONSTRAINT shopping_list_items_unit_id_foreign FOREIGN KEY (unit_id) REFERENCES public.units(id) ON DELETE SET NULL;


--
-- Name: shopping_lists shopping_lists_meal_plan_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.shopping_lists
    ADD CONSTRAINT shopping_lists_meal_plan_id_foreign FOREIGN KEY (meal_plan_id) REFERENCES public.meal_plans(id) ON DELETE CASCADE;


--
-- Name: tag_translations tag_translations_tag_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.tag_translations
    ADD CONSTRAINT tag_translations_tag_id_foreign FOREIGN KEY (tag_id) REFERENCES public.tags(id) ON DELETE CASCADE;


--
-- Name: unit_translations unit_translations_unit_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.unit_translations
    ADD CONSTRAINT unit_translations_unit_id_foreign FOREIGN KEY (unit_id) REFERENCES public.units(id) ON DELETE CASCADE;


--
-- Name: user_entitlements user_entitlements_granted_by_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_entitlements
    ADD CONSTRAINT user_entitlements_granted_by_foreign FOREIGN KEY (granted_by) REFERENCES public.users(id) ON DELETE SET NULL;


--
-- Name: user_entitlements user_entitlements_plan_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_entitlements
    ADD CONSTRAINT user_entitlements_plan_id_foreign FOREIGN KEY (plan_id) REFERENCES public.plans(id) ON DELETE RESTRICT;


--
-- Name: user_entitlements user_entitlements_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_entitlements
    ADD CONSTRAINT user_entitlements_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: user_recipe_ingredient_changes user_recipe_ingredient_changes_alternative_ingredient_id_foreig; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_ingredient_changes
    ADD CONSTRAINT user_recipe_ingredient_changes_alternative_ingredient_id_foreig FOREIGN KEY (alternative_ingredient_id) REFERENCES public.ingredients(id) ON DELETE RESTRICT;


--
-- Name: user_recipe_ingredient_changes user_recipe_ingredient_changes_line_recipe_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_ingredient_changes
    ADD CONSTRAINT user_recipe_ingredient_changes_line_recipe_foreign FOREIGN KEY (recipe_ingredient_id, recipe_id) REFERENCES public.recipe_ingredients(id, recipe_id) ON DELETE CASCADE;


--
-- Name: user_recipe_ingredient_changes user_recipe_ingredient_changes_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_ingredient_changes
    ADD CONSTRAINT user_recipe_ingredient_changes_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: user_recipe_ingredient_changes user_recipe_ingredient_changes_source_recipe_revision_id_foreig; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_ingredient_changes
    ADD CONSTRAINT user_recipe_ingredient_changes_source_recipe_revision_id_foreig FOREIGN KEY (source_recipe_revision_id) REFERENCES public.recipe_revisions(id) ON DELETE SET NULL;


--
-- Name: user_recipe_ingredient_changes user_recipe_ingredient_changes_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_ingredient_changes
    ADD CONSTRAINT user_recipe_ingredient_changes_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- Name: user_recipe_notes user_recipe_notes_recipe_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_notes
    ADD CONSTRAINT user_recipe_notes_recipe_id_foreign FOREIGN KEY (recipe_id) REFERENCES public.recipes(id) ON DELETE CASCADE;


--
-- Name: user_recipe_notes user_recipe_notes_user_id_foreign; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.user_recipe_notes
    ADD CONSTRAINT user_recipe_notes_user_id_foreign FOREIGN KEY (user_id) REFERENCES public.users(id) ON DELETE CASCADE;


--
-- PostgreSQL database dump complete
--

\unrestrict rJn2cpQVGyeA6ehNmhhde17BtQEUjrXsWMLQcygFCBRcSyjJmnEJEBjE2nYpb6f

--
-- PostgreSQL database dump
--

\restrict remH0egOJubTVZ1Y7Yglt3QJOyxejnguFJgnyC6TZpQFzZx33maXUvzdUNVffgr

-- Dumped from database version 16.15 (Ubuntu 16.15-0ubuntu0.24.04.1)
-- Dumped by pg_dump version 16.15 (Ubuntu 16.15-0ubuntu0.24.04.1)

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Data for Name: migrations; Type: TABLE DATA; Schema: public; Owner: -
--

COPY public.migrations (id, migration, batch) FROM stdin;
1	0001_01_01_000000_create_users_table	1
2	0001_01_01_000001_create_cache_table	1
3	0001_01_01_000002_create_jobs_table	1
4	2026_10_27_220150_create_lookup_tables	1
5	2026_10_27_220151_create_recipe_tables	1
6	2026_10_27_220152_create_media_tables	1
7	2026_10_27_220153_add_multilingual_search_indexes	1
8	2026_10_31_124040_add_parent_id_to_categories_table	1
9	2026_10_31_130405_add_media_id_to_categories_table	1
10	2026_10_31_132402_create_permission_tables	1
11	2026_10_31_133000_migrate_user_roles_to_spatie_roles	1
12	2026_10_31_133432_add_visibility_and_workflow_to_recipes_table	1
13	2026_10_31_135217_create_notifications_table	1
14	2026_10_31_135228_create_contributor_requests_table	1
15	2026_10_31_140239_add_permission_to_recipe_shares_table	1
16	2026_10_31_141020_create_plans_table	1
17	2026_10_31_141021_create_user_entitlements_table	1
18	2026_10_31_143032_drop_legacy_role_from_users_table	1
19	2026_11_01_085322_add_dashboard_indexes_to_recipes_table	1
20	2026_11_01_090926_add_created_at_index_to_recipes_table	1
21	2026_11_01_182849_extend_media_for_step_videos	1
22	2026_11_01_194016_create_households_tables	1
23	2026_11_01_195119_create_meal_plans_tables	1
24	2026_11_01_200234_create_shopping_lists_tables	1
25	2026_11_01_200825_create_meal_plan_templates_tables	1
26	2026_11_01_201424_create_batch_cooking_tables	1
27	2026_11_02_025820_create_user_recipe_notes_table	1
28	2026_11_02_030023_grant_personal_recipe_permissions_to_existing_roles	1
29	2026_11_02_030339_create_recipe_ratings_and_reports_tables	1
30	2026_11_02_031025_create_ingredient_substitutions_table	1
31	2026_11_02_031026_create_user_recipe_ingredient_changes_table	1
32	2026_11_02_034200_create_meal_plan_entry_substitutions_table	1
33	2026_11_02_132228_add_dietary_classification_to_tags	1
34	2026_11_02_132229_create_recipe_dietary_claims_table	1
35	2026_11_02_132230_create_dietary_claim_audits_table	1
36	2026_11_02_132231_grant_dietary_claim_permissions_to_existing_roles	1
37	2026_11_02_150324_create_ingredient_dietary_metadata_tables	1
38	2026_11_02_154104_create_recipe_revision_tables	1
39	2026_11_02_154105_add_recipe_revision_references	1
40	2026_11_02_154106_install_recipe_content_guard	1
41	2026_11_02_154107_grant_recipe_revision_permissions_to_existing_roles	1
42	2026_11_02_154108_backfill_baseline_recipe_revisions	1
43	2026_11_02_162032_enforce_dietary_claim_revision_binding	1
44	2026_11_02_165700_add_media_snapshot_to_recipe_revisions	1
45	2026_11_02_170157_add_validated_revision_to_ingredient_substitutions	1
46	2026_11_02_170454_add_recipe_revision_to_batch_cooks	1
47	2026_11_02_180000_create_recipe_reuse_permissions_table	1
48	2026_11_02_180100_extend_recipe_derivations_with_provenance	1
49	2026_11_02_180200_grant_recipe_variation_permissions	1
50	2026_11_02_190000_freeze_variation_publication_submissions	1
51	2026_11_03_075458_add_group_code_to_tags_table	1
52	2026_11_03_083549_create_ingredient_catalog_groups_tables	1
53	2026_11_03_083550_add_catalog_group_id_to_ingredients	1
54	2026_11_03_083551_add_encyclopedia_fields_to_ingredient_translations	1
55	2026_11_03_083552_create_ingredient_aliases_table	1
56	2026_11_03_083553_create_ingredient_media_table	1
57	2026_11_03_083554_grant_ingredient_catalog_group_permissions_to_existing_roles	1
58	2026_11_07_144302_add_nested_recipe_foundation	1
59	2026_11_07_150000_allow_private_retained_recipe_snapshots	1
60	2026_11_07_151000_index_private_snapshots_on_insert	1
61	2026_11_07_202129_create_recipe_step_groups_tables	1
62	2026_11_07_210000_create_meal_plan_entry_component_modes_table	1
63	2026_11_07_210749_create_cooking_sessions_table	1
64	2026_11_08_064349_add_source_requirements_to_shopping_list_items_table	1
65	2026_11_08_120000_create_meal_plan_shares_table	1
66	2026_11_08_133000_enforce_meal_plan_share_snapshot_immutability	1
67	2026_11_08_140000_allow_meal_plan_share_source_detach	1
68	2026_11_11_100000_create_analytics_tables	1
69	2026_11_11_100100_grant_analytics_admin_permissions	1
70	2026_11_11_130000_create_analytics_retention_state_table	1
71	2026_12_13_160000_create_editorial_content_tables	1
72	2026_12_13_160100_create_newsletter_tables	1
73	2026_12_13_160200_grant_editorial_permissions	1
74	2026_12_13_160300_bind_recipe_tips_to_reviewed_revisions	1
75	2026_12_13_165057_create_recipe_cooking_records_table	1
76	2026_12_13_180526_create_recipe_rating_replies_table	1
77	2026_12_13_180531_add_cooking_record_id_to_recipe_ratings	1
78	2026_12_13_180536_create_cooking_record_photos_table	1
\.


--
-- Name: migrations_id_seq; Type: SEQUENCE SET; Schema: public; Owner: -
--

SELECT pg_catalog.setval('public.migrations_id_seq', 78, true);


--
-- PostgreSQL database dump complete
--

\unrestrict remH0egOJubTVZ1Y7Yglt3QJOyxejnguFJgnyC6TZpQFzZx33maXUvzdUNVffgr
COMMIT;

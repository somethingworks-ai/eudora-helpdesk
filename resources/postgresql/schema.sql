--
-- PostgreSQL database dump
--

\restrict SsG8n7OurnB0cQdymPGl7pyMx7KjNi2J46CRqPlQ1nzvpbmeC014Tkqj7kckgEx

-- Dumped from database version 18.7
-- Dumped by pg_dump version 18.7

SET statement_timeout = 0;
SET lock_timeout = 0;
SET idle_in_transaction_session_timeout = 0;
SET transaction_timeout = 0;
SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SELECT pg_catalog.set_config('search_path', '', false);
SET check_function_bodies = false;
SET xmloption = content;
SET client_min_messages = warning;
SET row_security = off;

--
-- Name: public; Type: SCHEMA; Schema: -; Owner: -
--

-- *not* creating schema, since initdb creates it


SET default_tablespace = '';

SET default_table_access_method = heap;

--
-- Name: op_message_attachments; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.op_message_attachments (
    internal_id uuid DEFAULT gen_random_uuid() NOT NULL,
    message_id uuid NOT NULL,
    file_name character varying(255) NOT NULL,
    mime_type character varying(150),
    file_size bigint,
    s3_bucket character varying(255) NOT NULL,
    s3_object_key text NOT NULL,
    external_media_id character varying(255),
    created_at timestamp with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT op_message_attachments_file_size_check CHECK (((file_size IS NULL) OR (file_size >= 0)))
);


--
-- Name: op_messages; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.op_messages (
    internal_id uuid DEFAULT gen_random_uuid() NOT NULL,
    thread_internal_id uuid NOT NULL,
    message_datetime timestamp with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    message_source character varying(20) NOT NULL,
    message_text text,
    external_message_id character varying(255),
    raw_payload jsonb,
    created_at timestamp with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT op_messages_content_check CHECK (((message_text IS NOT NULL) OR (raw_payload IS NOT NULL))),
    CONSTRAINT op_messages_source_check CHECK (((message_source)::text = ANY ((ARRAY['customer'::character varying, 'ai'::character varying, 'agent'::character varying, 'system'::character varying])::text[])))
);


--
-- Name: op_threads; Type: TABLE; Schema: public; Owner: -
--

CREATE TABLE public.op_threads (
    internal_id uuid DEFAULT gen_random_uuid() NOT NULL,
    thread_id character varying(100) NOT NULL,
    channel character varying(20) NOT NULL,
    source_identifier character varying(255) NOT NULL,
    source_name character varying(255),
    wordpress_user_id bigint,
    thread_status character varying(20) DEFAULT 'open'::character varying NOT NULL,
    processing_status character varying(30) DEFAULT 'collecting'::character varying NOT NULL,
    ticket_number character varying(30),
    thread_started_at timestamp with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    last_activity_at timestamp with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    last_message text,
    created_at timestamp with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    updated_at timestamp with time zone DEFAULT CURRENT_TIMESTAMP NOT NULL,
    CONSTRAINT op_threads_channel_check CHECK (((channel)::text = ANY ((ARRAY['whatsapp'::character varying, 'email'::character varying, 'mattermost'::character varying])::text[]))),
    CONSTRAINT op_threads_processing_status_check CHECK (((processing_status)::text = ANY ((ARRAY['collecting'::character varying, 'ready_for_ticket'::character varying, 'ticket_created'::character varying, 'failed'::character varying])::text[]))),
    CONSTRAINT op_threads_status_check CHECK (((thread_status)::text = ANY ((ARRAY['open'::character varying, 'closed'::character varying])::text[])))
);


--
-- Name: op_message_attachments op_message_attachments_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.op_message_attachments
    ADD CONSTRAINT op_message_attachments_pkey PRIMARY KEY (internal_id);


--
-- Name: op_message_attachments op_message_attachments_s3_key_unique; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.op_message_attachments
    ADD CONSTRAINT op_message_attachments_s3_key_unique UNIQUE (s3_bucket, s3_object_key);


--
-- Name: op_messages op_messages_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.op_messages
    ADD CONSTRAINT op_messages_pkey PRIMARY KEY (internal_id);


--
-- Name: op_threads op_threads_pkey; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.op_threads
    ADD CONSTRAINT op_threads_pkey PRIMARY KEY (internal_id);


--
-- Name: op_threads op_threads_thread_id_key; Type: CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.op_threads
    ADD CONSTRAINT op_threads_thread_id_key UNIQUE (thread_id);


--
-- Name: op_message_attachments_message_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX op_message_attachments_message_idx ON public.op_message_attachments USING btree (message_id);


--
-- Name: op_messages_datetime_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX op_messages_datetime_idx ON public.op_messages USING btree (message_datetime DESC);


--
-- Name: op_messages_external_id_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX op_messages_external_id_idx ON public.op_messages USING btree (external_message_id) WHERE (external_message_id IS NOT NULL);


--
-- Name: op_messages_thread_datetime_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX op_messages_thread_datetime_idx ON public.op_messages USING btree (thread_internal_id, message_datetime);


--
-- Name: op_messages_thread_internal_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX op_messages_thread_internal_idx ON public.op_messages USING btree (thread_internal_id);


--
-- Name: op_threads_last_activity_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX op_threads_last_activity_idx ON public.op_threads USING btree (last_activity_at DESC);


--
-- Name: op_threads_one_open_thread_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE UNIQUE INDEX op_threads_one_open_thread_idx ON public.op_threads USING btree (channel, source_identifier) WHERE ((thread_status)::text = 'open'::text);


--
-- Name: op_threads_source_lookup_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX op_threads_source_lookup_idx ON public.op_threads USING btree (channel, source_identifier);


--
-- Name: op_threads_ticket_number_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX op_threads_ticket_number_idx ON public.op_threads USING btree (ticket_number);


--
-- Name: op_threads_wordpress_user_idx; Type: INDEX; Schema: public; Owner: -
--

CREATE INDEX op_threads_wordpress_user_idx ON public.op_threads USING btree (wordpress_user_id);


--
-- Name: op_message_attachments op_message_attachments_message_fk; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.op_message_attachments
    ADD CONSTRAINT op_message_attachments_message_fk FOREIGN KEY (message_id) REFERENCES public.op_messages(internal_id) ON DELETE CASCADE;


--
-- Name: op_messages op_messages_thread_fk; Type: FK CONSTRAINT; Schema: public; Owner: -
--

ALTER TABLE ONLY public.op_messages
    ADD CONSTRAINT op_messages_thread_fk FOREIGN KEY (thread_internal_id) REFERENCES public.op_threads(internal_id) ON DELETE CASCADE;


--
-- PostgreSQL database dump complete
--

\unrestrict SsG8n7OurnB0cQdymPGl7pyMx7KjNi2J46CRqPlQ1nzvpbmeC014Tkqj7kckgEx


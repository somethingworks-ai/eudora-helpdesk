import { Type } from "typebox";
import { defineToolPlugin } from "openclaw/plugin-sdk/tool-plugin";
import { readFile, realpath, stat } from "node:fs/promises";
import {
  basename,
  extname,
  isAbsolute,
  join,
  sep,
} from "node:path";

function getApiConfig() {
  const baseUrl = process.env.HELPDESK_API_BASE_URL;
  const username = process.env.HELPDESK_API_USERNAME;
  const password = process.env.HELPDESK_API_PASSWORD;

  if (!baseUrl || !username || !password) {
    throw new Error("Helpdesk API environment is not configured.");
  }

  return {
    baseUrl: baseUrl.replace(/\/+$/, ""),
    authorization:
      "Basic " +
      Buffer.from(`${username}:${password}`, "utf8").toString("base64"),
  };
}

async function parseResponse(
  response: Response,
): Promise<Record<string, unknown>> {
  const responseText = await response.text();

  if (!response.ok) {
    throw new Error(
      `Helpdesk API returned HTTP ${response.status}: ` +
        responseText.slice(0, 500),
    );
  }

  if (!responseText.trim()) {
    return {};
  }

  return JSON.parse(responseText) as Record<string, unknown>;
}

async function helpdeskGet(
  path: string,
  parameters: Record<string, string>,
): Promise<Record<string, unknown>> {
  const { baseUrl, authorization } = getApiConfig();
  const url = new URL(`${baseUrl}${path}`);

  for (const [key, value] of Object.entries(parameters)) {
    if (value !== "") {
      url.searchParams.set(key, value);
    }
  }

  const response = await fetch(url, {
    method: "GET",
    headers: {
      Authorization: authorization,
      Accept: "application/json",
    },
    signal: AbortSignal.timeout(15000),
  });

  return parseResponse(response);
}

async function helpdeskPost(
  path: string,
  body: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  const { baseUrl, authorization } = getApiConfig();

  const response = await fetch(`${baseUrl}${path}`, {
    method: "POST",
    headers: {
      Authorization: authorization,
      Accept: "application/json",
      "Content-Type": "application/json",
    },
    body: JSON.stringify(body),
    signal: AbortSignal.timeout(15000),
  });

  return parseResponse(response);
}


async function helpdeskPatch(
  path: string,
  body: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  const { baseUrl, authorization } = getApiConfig();

  const response = await fetch(`${baseUrl}${path}`, {
    method: "PATCH",
    headers: {
      Authorization: authorization,
      Accept: "application/json",
      "Content-Type": "application/json",
    },
    body: JSON.stringify(body),
    signal: AbortSignal.timeout(15000),
  });

  return parseResponse(response);
}

const INBOUND_MEDIA_ROOTS = [
  "/home/node/.openclaw/media/inbound",
  "/home/node/.openclaw/workspace/media/inbound",
];

const ALLOWED_ATTACHMENT_TYPES: Record<string, string> = {
  ".png": "image/png",
  ".jpg": "image/jpeg",
  ".jpeg": "image/jpeg",
  ".gif": "image/gif",
  ".webp": "image/webp",
  ".pdf": "application/pdf",
  ".txt": "text/plain",
  ".csv": "text/csv",
  ".doc": "application/msword",
  ".docx":
    "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
  ".xls": "application/vnd.ms-excel",
  ".xlsx":
    "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
};

async function resolveInboundAttachment(filePath: string) {
  let candidate = filePath.trim();

  if (candidate.startsWith("media://inbound/")) {
    candidate = join(
      INBOUND_MEDIA_ROOTS[0],
      candidate.slice("media://inbound/".length),
    );
  } else if (candidate.startsWith("media/inbound/")) {
    candidate = join(
      INBOUND_MEDIA_ROOTS[1],
      candidate.slice("media/inbound/".length),
    );
  } else if (!isAbsolute(candidate)) {
    throw new Error(
      "Attachment must use an OpenClaw inbound-media path.",
    );
  }

  const resolvedFile = await realpath(candidate);
  let insideAllowedRoot = false;

  for (const allowedRoot of INBOUND_MEDIA_ROOTS) {
    try {
      const resolvedRoot = await realpath(allowedRoot);

      if (
        resolvedFile === resolvedRoot ||
        resolvedFile.startsWith(`${resolvedRoot}${sep}`)
      ) {
        insideAllowedRoot = true;
        break;
      }
    } catch {
      // Ignore an inbound-media root that does not currently exist.
    }
  }

  if (!insideAllowedRoot) {
    throw new Error(
      "Attachment is outside the OpenClaw-managed inbound-media directories.",
    );
  }

  const fileStat = await stat(resolvedFile);

  if (!fileStat.isFile()) {
    throw new Error("Attachment path is not a regular file.");
  }

  if (fileStat.size < 1) {
    throw new Error("Attachment is empty.");
  }

  if (fileStat.size > 20 * 1024 * 1024) {
    throw new Error(
      "Attachment exceeds the 20 MB per-file limit.",
    );
  }

  if (fileStat.nlink > 1) {
    throw new Error(
      "Hard-linked attachments are not accepted.",
    );
  }

  const extension = extname(resolvedFile).toLowerCase();
  const contentType = ALLOWED_ATTACHMENT_TYPES[extension];

  if (!contentType) {
    throw new Error(
      `Unsupported attachment type: ${extension || "unknown"}.`,
    );
  }

  return {
    resolvedFile,
    contentType,
  };
}

async function helpdeskUploadAttachments(
  path: string,
  files: Array<{
    path: string;
    filename?: string;
  }>,
): Promise<Record<string, unknown>> {
  const { baseUrl, authorization } = getApiConfig();
  const formData = new FormData();

  for (const file of files) {
    const { resolvedFile, contentType } =
      await resolveInboundAttachment(file.path);

    const contents = await readFile(resolvedFile);
    const safeFilename = basename(
      file.filename?.trim() || basename(resolvedFile),
    );

    formData.append(
      "files[]",
      new Blob([new Uint8Array(contents)], {
        type: contentType,
      }),
      safeFilename,
    );
  }

  const response = await fetch(`${baseUrl}${path}`, {
    method: "POST",
    headers: {
      Authorization: authorization,
      Accept: "application/json",
    },
    body: formData,
    signal: AbortSignal.timeout(30000),
  });

  return parseResponse(response);
}

export default defineToolPlugin({
  id: "breezlab-helpdesk",
  name: "Breezlab Helpdesk",
  description:
    "Read verified Helpdesk data and create controlled support tickets.",

  tools: (tool) => [
    tool({
      name: "helpdesk_lookup_user",
      description:
        "Look up a Helpdesk user by exactly one identifier: WordPress user ID, Mattermost user ID, or phone number.",
      parameters: Type.Object(
        {
          id: Type.Optional(
            Type.Integer({
              minimum: 1,
              description: "WordPress user ID.",
            }),
          ),
          mattermost_user_id: Type.Optional(
            Type.String({
              minLength: 1,
              description: "Immutable Mattermost user ID.",
            }),
          ),
          phone: Type.Optional(
            Type.String({
              minLength: 1,
              description:
                "Customer phone number in normalised international format without a plus sign.",
            }),
          ),
        },
        { additionalProperties: false },
      ),
      execute: async ({ id, mattermost_user_id, phone }) => {
        const supplied = [id, mattermost_user_id, phone].filter(
          (value) => value !== undefined && value !== "",
        );

        if (supplied.length !== 1) {
          throw new Error(
            "Provide exactly one of id, mattermost_user_id, or phone.",
          );
        }

        return helpdeskGet("/users/lookup", {
          id: id === undefined ? "" : String(id),
          mattermost_user_id: mattermost_user_id ?? "",
          phone: phone ?? "",
        });
      },
    }),

    tool({
      name: "helpdesk_list_projects",
      description:
        "List active Helpdesk projects available to a customer contact. Use exactly one of contact ID, email, or phone.",
      parameters: Type.Object(
        {
          contact_id: Type.Optional(
            Type.Integer({
              minimum: 1,
              description: "WordPress customer contact user ID.",
            }),
          ),
          email: Type.Optional(
            Type.String({
              minLength: 3,
              description: "Customer contact email address.",
            }),
          ),
          phone: Type.Optional(
            Type.String({
              minLength: 1,
              description:
                "Customer phone number in normalised international format without a plus sign.",
            }),
          ),
          include_inactive: Type.Optional(
            Type.Boolean({
              description: "Include inactive projects. Defaults to false.",
            }),
          ),
        },
        { additionalProperties: false },
      ),
      execute: async ({
        contact_id,
        email,
        phone,
        include_inactive,
      }) => {
        const supplied = [contact_id, email, phone].filter(
          (value) => value !== undefined && value !== "",
        );

        if (supplied.length !== 1) {
          throw new Error(
            "Provide exactly one of contact_id, email, or phone.",
          );
        }

        return helpdeskGet("/projects/by-contact", {
          contact_id:
            contact_id === undefined ? "" : String(contact_id),
          email: email ?? "",
          phone: phone ?? "",
          include_inactive: include_inactive ? "1" : "0",
        });
      },
    }),

    tool({
      name: "helpdesk_get_ticket",
      description:
        "Retrieve one Helpdesk ticket by its human-readable reference. Customer-facing use excludes internal notes.",
      parameters: Type.Object(
        {
          ticket_reference: Type.String({
            minLength: 1,
            description: "Ticket reference such as HD-2026-00001.",
          }),
          include_replies: Type.Optional(
            Type.Boolean({
              description: "Include ticket replies. Defaults to true.",
            }),
          ),
        },
        { additionalProperties: false },
      ),
      execute: async ({ ticket_reference, include_replies }) => {
        return helpdeskGet(
          `/tickets/${encodeURIComponent(ticket_reference)}`,
          {
            include_replies:
              include_replies === false ? "0" : "1",
            include_internal: "0",
          },
        );
      },
    }),

    tool({
      name: "helpdesk_create_ticket",
      description:
        "Create a Helpdesk support ticket only after the customer and project have been verified. Use this only when the user explicitly asks to create a ticket.",
      parameters: Type.Object(
        {
          subject: Type.String({
            minLength: 3,
            maxLength: 200,
            description: "Short customer-facing ticket subject.",
          }),
          description: Type.String({
            minLength: 3,
            description:
              "Clear description of the issue and relevant information gathered from the customer.",
          }),
          customer_user: Type.Integer({
            minimum: 1,
            description: "Verified WordPress customer contact user ID.",
          }),
          support_project: Type.Integer({
            minimum: 1,
            description:
              "Verified Helpdesk project ID belonging to the customer.",
          }),
          external_message_id: Type.Optional(
            Type.String({
              minLength: 1,
              description:
                "Original WhatsApp, email, or Mattermost message ID used to prevent duplicate intake.",
            }),
          ),
          mattermost_thread_id: Type.Optional(
            Type.String({
              minLength: 1,
              description:
                "Mattermost thread ID associated with this ticket.",
            }),
          ),
        },
        { additionalProperties: false },
      ),
      execute: async ({
        subject,
        description,
        customer_user,
        support_project,
        external_message_id,
        mattermost_thread_id,
      }) => {
        return helpdeskPost("/tickets", {
          subject,
          description,
          customer_user,
          support_project,
          ticket_status: "open",
          ticket_source: "mattermost",
          ...(external_message_id
            ? { external_message_id }
            : {}),
          ...(mattermost_thread_id
            ? { mattermost_thread_id }
            : {}),
        });
      },
    }),

    tool({
      name: "helpdesk_add_reply",
      description:
        "Add a reply or internal note to an existing Helpdesk ticket. Use only when the user explicitly asks to send or record the message.",
      parameters: Type.Object(
        {
          ticket_reference: Type.String({
            minLength: 1,
            description: "Existing ticket reference, such as HD-2026-00003.",
          }),
          message: Type.String({
            minLength: 1,
            description: "Reply or internal-note content.",
          }),
          internal_note: Type.Optional(
            Type.Boolean({
              description:
                "Set true for an internal note hidden from the customer. Defaults to false.",
            }),
          ),
          external_message_id: Type.Optional(
            Type.String({
              minLength: 1,
              description:
                "Original Mattermost or WhatsApp message ID used to prevent duplicate replies.",
            }),
          ),
        },
        { additionalProperties: false },
      ),
      execute: async ({
        ticket_reference,
        message,
        internal_note,
        external_message_id,
      }) => {
        return helpdeskPost(
          `/tickets/${encodeURIComponent(ticket_reference)}/replies`,
          {
            message,
            reply_source: "mattermost",
            internal_note: internal_note === true,
            sender_user: 3,
            sender_name: "Eudora",
            ...(external_message_id
              ? { external_message_id }
              : {}),
          },
        );
      },
    }),

    tool({
      name: "helpdesk_set_mattermost_thread",
      description:
        "Save the Mattermost root post ID for an existing Helpdesk ticket after the ticket notification has been posted successfully.",
      parameters: Type.Object(
        {
          ticket_reference: Type.String({
            minLength: 1,
            description:
              "Existing ticket reference, such as HD-2026-00005.",
          }),
          mattermost_thread_id: Type.String({
            minLength: 1,
            description:
              "Mattermost root post ID returned after creating the ticket notification.",
          }),
        },
        { additionalProperties: false },
      ),
      execute: async ({
        ticket_reference,
        mattermost_thread_id,
      }) => {
        return helpdeskPatch(
          `/tickets/${encodeURIComponent(ticket_reference)}`,
          {
            mattermost_thread_id,
          },
        );
      },
    }),


    tool({
      name: "helpdesk_update_ticket",
      description:
        "Update only the status of an existing Helpdesk ticket. Use only when the user explicitly requests or confirms the status change.",
      parameters: Type.Object(
        {
          ticket_reference: Type.String({
            minLength: 1,
            description: "Existing ticket reference, such as HD-2026-00003.",
          }),
          ticket_status: Type.String({
            minLength: 1,
            maxLength: 50,
            description:
              "Exact Helpdesk status slug, such as open or closed.",
          }),
        },
        { additionalProperties: false },
      ),
      execute: async ({
        ticket_reference,
        ticket_status,
      }) => {
        return helpdeskPatch(
          `/tickets/${encodeURIComponent(ticket_reference)}`,
          {
            ticket_status,
          },
        );
      },
    }),

    tool({
      name: "helpdesk_upload_ticket_attachments",
      description:
        "Upload one or more inbound Mattermost attachments to an existing Helpdesk ticket. Only OpenClaw-managed inbound-media files are accepted.",
      parameters: Type.Object(
        {
          ticket_reference: Type.String({
            minLength: 1,
            description: "Existing ticket reference.",
          }),
          files: Type.Array(
            Type.Object(
              {
                path: Type.String({
                  minLength: 1,
                  description:
                    "OpenClaw inbound attachment path supplied with the current message.",
                }),
                filename: Type.Optional(
                  Type.String({
                    minLength: 1,
                    maxLength: 255,
                    description:
                      "Original filename shown to Helpdesk users.",
                  }),
                ),
              },
              { additionalProperties: false },
            ),
            {
              minItems: 1,
              maxItems: 5,
              description:
                "One to five attachments from the current Mattermost message.",
            },
          ),
        },
        { additionalProperties: false },
      ),
      execute: async ({ ticket_reference, files }) => {
        return helpdeskUploadAttachments(
          `/tickets/${encodeURIComponent(ticket_reference)}/attachments`,
          files,
        );
      },
    }),

    tool({
      name: "helpdesk_upload_reply_attachments",
      description:
        "Upload one or more inbound Mattermost attachments to a specific Helpdesk ticket reply. Only OpenClaw-managed inbound-media files are accepted.",
      parameters: Type.Object(
        {
          ticket_reference: Type.String({
            minLength: 1,
            description: "Existing ticket reference.",
          }),
          reply_id: Type.Integer({
            minimum: 1,
            description:
              "Existing numeric Helpdesk reply ID that will own the attachments.",
          }),
          files: Type.Array(
            Type.Object(
              {
                path: Type.String({
                  minLength: 1,
                  description:
                    "OpenClaw inbound attachment path supplied with the current message.",
                }),
                filename: Type.Optional(
                  Type.String({
                    minLength: 1,
                    maxLength: 255,
                    description:
                      "Original filename shown to Helpdesk users.",
                  }),
                ),
              },
              { additionalProperties: false },
            ),
            {
              minItems: 1,
              maxItems: 5,
              description:
                "One to five attachments from the current Mattermost message.",
            },
          ),
        },
        { additionalProperties: false },
      ),
      execute: async ({
        ticket_reference,
        reply_id,
        files,
      }) => {
        return helpdeskUploadAttachments(
          `/tickets/${encodeURIComponent(ticket_reference)}` +
            `/replies/${reply_id}/attachments`,
          files,
        );
      },
    }),

  ],
});

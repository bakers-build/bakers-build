// Where a ticket's threads live. Its routes carry no project, so the ticket names it.
import type { TicketDetailDocument } from '../../../types.js';

/** The ticket and its project as a list of threads takes them; none without a readable project. */
export function ticketThreadScope({ data, included }: TicketDetailDocument) {
  const ref = data?.relationships?.project_id?.data;
  if (!data?.id || !ref || Array.isArray(ref)) return undefined;
  const project = included?.find(
    ({ id, type }) => id === ref.id && type === 'bb_project--bb_project',
  );
  const name = String(project?.attributes?.name ?? ref.id);
  return {
    project: { id: ref.id, name, slug: name },
    ticket: {
      id: data.id,
      identifier: String(data.attributes?.identifier ?? ''),
    },
  };
}

/** The route parameters of a thread opened from the ticket. */
export function ticketThreadParams(
  document: TicketDetailDocument,
): Record<string, string> {
  const project = ticketThreadScope(document)?.project;
  return project ? { projectId: project.id, projectName: project.name } : {};
}

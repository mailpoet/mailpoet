import { __ } from '@wordpress/i18n';
import { useState, useEffect } from '@wordpress/element';
import { select, dispatch } from '@wordpress/data';
import { store as coreDataStore, useEntityProp } from '@wordpress/core-data';
import { store as editorStore } from '@wordpress/editor';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { MailPoet } from 'mailpoet';
import { buildRestApiPath } from 'common/dataviews';
import { MAILPOET_EMAIL_POST_TYPE } from '../constants';
import type { MailPoetEmailData } from './mailpoet-email-data';
import { shareInFlight } from './share-in-flight';

export type RecipientType = 'all_subscribers' | 'segment';

export type Segment = {
  id: string;
  name: string;
  type: string;
  subscribers: string;
  deleted_at?: string;
  count_all?: string;
  subscribers_count?: {
    all: string;
    subscribed: string;
    unsubscribed: string;
    unconfirmed: string;
    bounced: string;
    inactive: string;
    trash: string;
  };
};

type ListingResponse<T> = {
  data: {
    items: T[];
    meta: {
      pages: number;
    };
  };
};

const EMPTY_ARRAY: number[] = [];
const SEGMENTS_PER_PAGE = 100;

async function fetchSegmentPage<T>(
  path: string,
  page: number,
): Promise<ListingResponse<T>> {
  return apiFetch<ListingResponse<T>>({
    url: buildRestApiPath(
      window.mailpoet_segments_api.root,
      addQueryArgs(path, {
        page,
        per_page: SEGMENTS_PER_PAGE,
      }),
    ),
    method: 'GET',
    headers: {
      'X-WP-Nonce': window.mailpoet_segments_api.nonce,
    },
  });
}

async function fetchAllSegments<T>(path: string): Promise<T[]> {
  const items: T[] = [];
  let page = 1;
  let totalPages: number;

  do {
    // eslint-disable-next-line no-await-in-loop
    const response = await fetchSegmentPage<T>(path, page);
    items.push(...response.data.items);
    totalPages = response.data.meta.pages;
    page += 1;
  } while (page <= totalPages);

  return items;
}

export type UseRecipients = {
  isLoadingSegments: boolean;
  recipientType: RecipientType;
  handleRecipientTypeChange: (newType: RecipientType) => void;
  segments: Segment[];
  selectedSegments: Segment[];
  setSelectedSegments: (segmentNames: string[]) => void;
  recipientCount: number | null;
  isLoadingRecipientCount: boolean;
  recipientCountFailed: boolean;
  recipientLabel: string;
  totalRecipientCount: number;
};

/**
 * Encapsulates recipient selection for an email: all subscribers, or any mix
 * of lists and dynamic segments picked in a token field. Shared between the
 * recipients sidebar row and the review & send panel.
 */
export function useRecipients(): UseRecipients {
  const [mailpoetEmailData] = useEntityProp<MailPoetEmailData>(
    'postType',
    MAILPOET_EMAIL_POST_TYPE,
    'mailpoet_data',
  );

  const selectedSegmentIds = mailpoetEmailData?.segment_ids || EMPTY_ARRAY;
  const recipientType: RecipientType =
    mailpoetEmailData?.send_to_all_subscribers ? 'all_subscribers' : 'segment';

  const [segments, setSegments] = useState<Segment[]>([]);
  const [isLoadingSegments, setIsLoadingSegments] = useState(true);
  const [recipientCount, setRecipientCount] = useState<number | null>(null);
  const [isLoadingRecipientCount, setIsLoadingRecipientCount] = useState(false);
  const [recipientCountFailed, setRecipientCountFailed] = useState(false);

  // Fetch segments on mount.
  useEffect(() => {
    let mounted = true;
    setIsLoadingSegments(true);

    // Fetch both segments and dynamic_segments in parallel. The sidebar and the
    // send panel each use this hook, so they share the pending requests.
    const segmentsPromise = shareInFlight('segments', () =>
      fetchAllSegments<Segment>('/mailpoet/v1/segments'),
    );
    const dynamicSegmentsPromise = shareInFlight('dynamic-segments', () =>
      fetchAllSegments<Segment>('/mailpoet/v1/dynamic-segments'),
    );

    Promise.all([segmentsPromise, dynamicSegmentsPromise])
      .then(([staticSegments, dynamicSegments]) => {
        const allSegments = [
          ...staticSegments,
          ...dynamicSegments.map((segment) => ({
            ...segment,
            type: 'dynamic',
          })),
        ];
        const activeSegments = allSegments.filter(
          (segment: Segment) => !segment.deleted_at,
        );
        if (mounted) {
          setSegments(activeSegments);
        }
      })
      .catch(() => {
        if (mounted) {
          setSegments([]);
        }
      })
      .finally(() => {
        if (mounted) {
          setIsLoadingSegments(false);
        }
      });

    return () => {
      mounted = false;
    };
  }, []);

  // Fetch the deduplicated count of the people the email would go to.
  useEffect(() => {
    const isAllSubscribers = recipientType === 'all_subscribers';
    if (!isAllSubscribers && selectedSegmentIds.length === 0) {
      setRecipientCount(null);
      setRecipientCountFailed(false);
      setIsLoadingRecipientCount(false);
      return undefined;
    }

    let mounted = true;
    setIsLoadingRecipientCount(true);
    setRecipientCountFailed(false);

    const data = isAllSubscribers
      ? { allSubscribers: true }
      : { segmentIds: selectedSegmentIds };
    void shareInFlight(`count:${JSON.stringify(data)}`, () =>
      Promise.resolve(
        MailPoet.Ajax.post({
          api_version: window.mailpoet_api_version,
          endpoint: 'segments',
          action: 'subscriberCount',
          data,
        }),
      ),
    )
      .then((response) => {
        if (mounted) {
          setRecipientCount(response?.data?.count as number);
        }
      })
      .catch(() => {
        if (mounted) {
          // Keep the send flow usable: a failed/timed-out exact count must not
          // read as "zero recipients".
          setRecipientCount(null);
          setRecipientCountFailed(true);
        }
      })
      .finally(() => {
        if (mounted) {
          setIsLoadingRecipientCount(false);
        }
      });

    return () => {
      mounted = false;
    };
  }, [recipientType, selectedSegmentIds]);

  const updateRecipients = (
    sendToAllSubscribers: boolean,
    segmentIds: string[],
  ) => {
    const postId = select(editorStore).getCurrentPostId();
    const editedPost = select(coreDataStore).getEditedEntityRecord(
      'postType',
      MAILPOET_EMAIL_POST_TYPE,
      postId,
    );
    // @ts-expect-error Property 'mailpoet_data' does not exist on type 'Updatable<Attachment<any>>'.
    const mailpoetData = editedPost?.mailpoet_data || {};
    void dispatch(coreDataStore).editEntityRecord(
      'postType',
      MAILPOET_EMAIL_POST_TYPE,
      postId,
      {
        mailpoet_data: {
          ...mailpoetData,
          send_to_all_subscribers: sendToAllSubscribers,
          segment_ids: segmentIds,
        },
      },
    );
  };

  const setSelectedSegments = (segmentNames: string[]) => {
    const segmentIds = segmentNames
      .map((name) => {
        const segment = segments.find((_segment) => _segment.name === name);
        return segment ? segment.id : null;
      })
      .filter((id): id is string => id !== null);

    updateRecipients(false, segmentIds);
  };

  const handleRecipientTypeChange = (newType: RecipientType) => {
    updateRecipients(newType === 'all_subscribers', []);
  };

  const selectedSegments: Segment[] = selectedSegmentIds
    .map((id): Segment | undefined =>
      segments.find(
        (segment: Segment) => segment.id.toString() === id.toString(),
      ),
    )
    .filter((segment): segment is Segment => segment !== undefined);

  let recipientLabel: string = __('Select recipients', 'mailpoet');
  if (recipientType === 'all_subscribers') {
    recipientLabel = __('All subscribers', 'mailpoet');
  } else if (selectedSegments.length > 0) {
    recipientLabel = selectedSegments.map((segment) => segment.name).join(', ');
  }

  const totalRecipientCount = recipientCount ?? 0;

  return {
    isLoadingSegments,
    recipientType,
    handleRecipientTypeChange,
    segments,
    selectedSegments,
    setSelectedSegments,
    recipientCount,
    isLoadingRecipientCount,
    recipientCountFailed,
    recipientLabel,
    totalRecipientCount,
  };
}

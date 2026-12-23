<?php
/**
 * The demo community in English: who is in it, what they did and what they said to each other.
 *
 * People, kudos and challenges are listed in the order they are added, so a smaller demo is the
 * start of this list. "from" and "to" are positions in people; they wrap when fewer are added.
 *
 * @package WB_Gamification
 */

defined( 'ABSPATH' ) || exit;

return array(
	'people'     => array( 'Maya Lindqvist', 'Daniel Okafor', 'Priya Raman', 'Tom Hartley', 'Lucia Moreno', 'Kenji Sato', 'Amara Diallo', 'Noah Becker', 'Elena Petrova', 'Sam Whitfield', 'Grace Mwangi', 'Oliver Dunn' ),
	'badges'     => array(
		array(
			'id'          => 'warm_welcome',
			'name'        => 'Warm Welcome',
			'description' => 'Said hello to someone new in their first week.',
			'image'       => 'welcome.svg',
			'holders'     => array( 0, 1, 2, 4, 6 ),
		),
		array(
			'id'          => 'helping_hand',
			'name'        => 'Helping Hand',
			'description' => 'Answered ten questions other members had.',
			'image'       => 'mentor.svg',
			'holders'     => array( 0, 2 ),
		),
		array(
			'id'          => 'storyteller',
			'name'        => 'Storyteller',
			'description' => 'Shared five posts people came back to read.',
			'image'       => 'content_creator.svg',
			'holders'     => array( 1, 3, 5 ),
		),
		array(
			'id'          => 'bright_idea',
			'name'        => 'Bright Idea',
			'description' => 'Suggested something the community now does.',
			'image'       => 'top_contributor.svg',
			'holders'     => array( 0 ),
		),
	),
	'kudos'      => array(
		array( 1, 0, 'Thank you for walking me through the setup. I would still be stuck.' ),
		array( 2, 0, 'Your notes from Tuesday saved our whole team an afternoon.' ),
		array( 0, 2, 'Best question of the week. It got everyone talking.' ),
		array( 3, 1, 'Loved the photo story from the harbour walk.' ),
		array( 4, 2, 'Thanks for checking in on the new people. It shows.' ),
		array( 5, 3, 'That checklist is now pinned above my desk.' ),
		array( 6, 4, 'You made my first week here easy.' ),
		array( 0, 5, 'Great talk, and thank you for sharing the slides.' ),
		array( 7, 6, 'The way you explained that was brilliant.' ),
		array( 2, 7, 'Quiet work, big difference. We noticed.' ),
	),
	'challenges' => array(
		array(
			'title'  => 'Share five posts this month',
			'action' => 'wp_publish_post',
			'target' => 5,
			'bonus'  => 50,
			'done'   => array( 0, 1 ),
		),
		array(
			'title'  => 'Join ten conversations',
			'action' => 'wp_leave_comment',
			'target' => 10,
			'bonus'  => 30,
			'done'   => array( 2 ),
		),
	),
);

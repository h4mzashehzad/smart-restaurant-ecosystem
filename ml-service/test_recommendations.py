import unittest
from decimal import Decimal
from unittest.mock import MagicMock, patch

from models.recommender import MenuRecommender


def menu_item(item_id, cuisine='Pakistani', popularity=0, **features):
    return {
        'id': item_id,
        'restaurant_id': 1,
        'cuisine_type': cuisine,
        'spice_level': 'mild',
        'popularity_score': popularity,
        **features,
    }


class RecommenderTests(unittest.TestCase):
    def setUp(self):
        self.recommender = MenuRecommender()

    def test_database_cuisine_preferences_personalize_instead_of_falling_back(self):
        preferences = [{'preference_type': 'cuisine', 'preference_value': 'Pakistani', 'weight': Decimal('3.00')}]
        result = self.recommender.recommend(preferences, [
            menu_item(1, cuisine='Italian', popularity=999),
            menu_item(2, popularity=0),
        ])
        self.assertEqual(result[0]['menu_item_id'], 2)
        self.assertIn('Pakistani', result[0]['reason'])
        self.assertTrue(all(0 <= item['score'] <= 1 for item in result))

    def test_database_dietary_preferences_match_item_features(self):
        preferences = [{'preference_type': 'dietary', 'preference_value': 'is_vegan', 'weight': 2}]
        result = self.recommender.recommend(preferences, [
            menu_item(1, popularity=900, is_vegan=False),
            menu_item(2, is_vegan=True),
        ])
        self.assertEqual(result[0]['menu_item_id'], 2)
        self.assertEqual(result[0]['reason'], 'Matches your dietary preferences')

    def test_no_spice_is_a_valid_preference(self):
        preferences = [{'preference_type': 'spice_level', 'preference_value': 'none', 'weight': 1}]
        result = self.recommender.recommend(preferences, [
            menu_item(1, spice_level='hot'), menu_item(2, spice_level='none'),
        ])
        self.assertEqual(result[0]['menu_item_id'], 2)

    def test_popularity_fallback_fits_database_score_range(self):
        result = self.recommender.recommend([], [menu_item(1, popularity=Decimal('999.99')), menu_item(2, popularity=50)])
        self.assertEqual(result[0]['menu_item_id'], 1)
        self.assertEqual(result[0]['score'], 1.0)
        self.assertTrue(all(0 <= item['score'] <= 1 for item in result))
        self.assertTrue(all(item['reason'] == 'Popular choice' for item in result))

    def test_null_and_zero_popularity_are_supported(self):
        result = self.recommender.recommend([], [menu_item(2, popularity=None), menu_item(1, popularity=0)])
        self.assertEqual([item['menu_item_id'] for item in result], [1, 2])
        self.assertEqual([item['score'] for item in result], [0.0, 0.0])

    def test_unsupported_preferences_fall_back_to_popularity(self):
        result = self.recommender.recommend([
            {'preference_type': 'category', 'preference_value': 'mains', 'weight': 3},
        ], [menu_item(1, popularity=10)])
        self.assertEqual(result[0]['reason'], 'Popular choice')

    def test_menu_limit_and_empty_menu(self):
        self.assertEqual(self.recommender.recommend([], []), [])
        self.assertEqual(len(self.recommender.recommend([], [menu_item(i) for i in range(10)], 3)), 3)

    def test_personalized_scores_are_bounded_with_null_popularity(self):
        result = self.recommender.recommend([
            {'preference_type': 'cuisine', 'preference_value': 'Pakistani', 'weight': 3},
        ], [menu_item(1, popularity=None)])
        self.assertGreater(result[0]['score'], 0)
        self.assertLessEqual(result[0]['score'], 1)


class RecommendationEndpointTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        # Recommendation tests do not need sentiment model assets or a running database.
        with patch('models.sentiment_analyzer.SentimentAnalyzer'):
            import app as ml_app
        cls.ml_app = ml_app

    def setUp(self):
        self.client = self.ml_app.app.test_client()
        self.connection = MagicMock()
        self.cursor = self.connection.cursor.return_value
        self.db_patch = patch.object(self.ml_app, 'get_db_connection', return_value=self.connection)
        self.db_patch.start()
        self.addCleanup(self.db_patch.stop)

    def test_each_restaurant_receives_its_own_top_recommendations(self):
        self.cursor.fetchall.side_effect = [
            [{'preference_type': 'cuisine', 'preference_value': 'Pakistani', 'weight': 3}],
            [menu_item(1), menu_item(2, restaurant_id=2), menu_item(3, restaurant_id=2)],
        ]
        response = self.client.post('/api/ml/recommendations/generate', json={'user_id': 7, 'max_recommendations': 1})
        self.assertEqual(response.status_code, 200)
        result = response.get_json()
        self.assertTrue(result['success'])
        self.assertEqual({item['menu_item_id'] for item in result['recommendations']}, {1, 2})
        self.cursor.execute.assert_any_call('SELECT * FROM user_preferences WHERE user_id = %s', (7,))
        self.cursor.execute.assert_any_call('SELECT * FROM menu_items WHERE is_available = 1')
        self.cursor.close.assert_called_once()
        self.connection.close.assert_called_once()

    def test_guest_request_uses_popularity(self):
        self.cursor.fetchall.return_value = [menu_item(1, popularity=750)]
        response = self.client.post('/api/ml/recommendations/generate', json={})
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.get_json()['recommendations'][0]['reason'], 'Popular choice')
        self.cursor.execute.assert_called_once_with('SELECT * FROM menu_items WHERE is_available = 1')

    def test_invalid_parameters_never_connect_to_database(self):
        for payload in [[], {'user_id': 0}, {'user_id': True}, {'user_id': '7'},
                        {'max_recommendations': 0}, {'max_recommendations': 101},
                        {'max_recommendations': True}, {'max_recommendations': 1.5}]:
            with self.subTest(payload=payload):
                response = self.client.post('/api/ml/recommendations/generate', json=payload)
                self.assertEqual(response.status_code, 400)
        self.ml_app.get_db_connection.assert_not_called()

    def test_cursor_initialization_failure_returns_original_error_and_closes_connection(self):
        self.connection.cursor.side_effect = RuntimeError('Cursor unavailable')
        response = self.client.post('/api/ml/recommendations/generate', json={'user_id': 7})
        self.assertEqual(response.status_code, 500)
        self.assertEqual(response.get_json()['error'], 'Cursor unavailable')
        self.connection.close.assert_called_once()


if __name__ == '__main__':
    unittest.main()
